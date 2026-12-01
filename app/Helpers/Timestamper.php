<?php

namespace App\Helpers;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

/**
 * Adds an RFC 3161 timestamp to a detached CMS signature, as the id-aa-timeStampToken unsigned
 * attribute of its SignerInfo (what PAdES-T and Adobe Reader read). The timestamp proves the
 * signature existed while the certificate was valid, so it stays valid after the certificate expires.
 *
 * The authority URL is operator configuration, not request input, so it is not filtered by PublicHost.
 */
class Timestamper
{
    private const CONTENT_TYPE_REQUEST = 'application/timestamp-query';

    // id-aa-timeStampToken, 1.2.840.113549.1.9.16.2.14
    private const OID_TIMESTAMP_TOKEN = "\x2A\x86\x48\x86\xF7\x0D\x01\x09\x10\x02\x0E";

    // sha-256, 2.16.840.1.101.3.4.2.1
    private const OID_SHA256 = "\x60\x86\x48\x01\x65\x03\x04\x02\x01";

    // The nonce binds a reply to its request. 8 random bytes: no replay, and a positive INTEGER.
    private const NONCE_BYTES = 8;

    // TimeStampResp PKIStatus: granted (0) and grantedWithMods (1) both carry a token.
    private const STATUS_GRANTED = [0, 1];

    // Largest reply read, so a hostile or broken authority cannot exhaust memory. A token is a few KB.
    private const MAX_RESPONSE_BYTES = 65536;

    private ClientInterface $client;

    public function __construct(
        private readonly string $url,
        private readonly int $timeoutSeconds = 10,
        ?ClientInterface $client = null,
    ) {
        $this->client = $client ?? new Client();
    }

    /**
     * Returns $cms (DER) with a timestamp token over its signature value added.
     *
     * @throws RuntimeException when the CMS has an unexpected shape or the authority refuses
     */
    public function attachTo(string $cms): string
    {
        $contentInfo = self::only(Der::children($cms), 0x30, 'ContentInfo');
        [$type, $explicit] = self::pair(Der::children($contentInfo['content']), 'ContentInfo');
        $signedData = self::only(Der::children($explicit['content']), 0x30, 'SignedData');
        $parts = Der::children($signedData['content']);
        $signerInfos = end($parts);
        if ($signerInfos === false || $signerInfos['tag'] !== 0x31) {
            throw new RuntimeException('Cannot timestamp: SignedData has no signerInfos.');
        }
        $signerInfo = self::only(Der::children($signerInfos['content']), 0x30, 'SignerInfo');
        $fields = Der::children($signerInfo['content']);

        $signature = null;
        foreach ($fields as $field) {
            if ($field['tag'] === 0xA1) {
                throw new RuntimeException('Cannot timestamp: the signature already has unsigned attributes.');
            }
            if ($field['tag'] === 0x04) {
                $signature = $field['content'];
            }
        }
        if ($signature === null) {
            throw new RuntimeException('Cannot timestamp: signature value not found.');
        }

        $attribute = Der::encode(0x30, Der::encode(0x06, self::OID_TIMESTAMP_TOKEN) . Der::encode(0x31, $this->token($signature)));
        $fields[] = ['raw' => Der::encode(0xA1, $attribute)];

        $signerInfoDer = Der::encode(0x30, implode('', array_column($fields, 'raw')));
        $parts[count($parts) - 1] = ['raw' => Der::encode(0x31, $signerInfoDer)];
        $signedDataDer = Der::encode(0x30, implode('', array_column($parts, 'raw')));

        return Der::encode(0x30, $type['raw'] . Der::encode(0xA0, $signedDataDer));
    }

    /**
     * Asks the authority for a timestamp token (a DER ContentInfo) over SHA-256($data).
     */
    public function token(string $data): string
    {
        $hash = hash('sha256', $data, true);
        $nonce = random_bytes(self::NONCE_BYTES);
        // Top bit clear (positive INTEGER) and top byte non-zero (no leading zero to strip).
        $nonce[0] = chr((ord($nonce[0]) & 0x7F) | 0x40);

        $request = Der::encode(0x30,
            Der::encode(0x02, "\x01")
            . Der::encode(0x30,
                Der::encode(0x30, Der::encode(0x06, self::OID_SHA256) . Der::encode(0x05, ''))
                . Der::encode(0x04, $hash))
            . Der::encode(0x02, $nonce)
            // certReq: ask for the authority's certificate, so readers can check the token offline.
            . Der::encode(0x01, "\xFF"));

        try {
            $response = $this->client->request('POST', $this->url, [
                'body' => $request,
                'headers' => ['Content-Type' => self::CONTENT_TYPE_REQUEST, 'Accept' => 'application/timestamp-reply'],
                'timeout' => $this->timeoutSeconds,
                'connect_timeout' => $this->timeoutSeconds,
                'allow_redirects' => false,
            ]);
            $body = $response->getBody()->read(self::MAX_RESPONSE_BYTES + 1);
        } catch (GuzzleException $e) {
            throw new RuntimeException('Timestamp authority request failed: ' . $e->getMessage(), 0, $e);
        }
        if (strlen($body) > self::MAX_RESPONSE_BYTES) {
            throw new RuntimeException('Timestamp authority reply is too large.');
        }

        return $this->tokenFrom($body, $hash, $nonce);
    }

    private function tokenFrom(string $reply, string $hash, string $nonce): string
    {
        $response = self::only(Der::children($reply), 0x30, 'TimeStampResp');
        $kids = Der::children($response['content']);
        if (($kids[0]['tag'] ?? null) !== 0x30) {
            throw new RuntimeException('Cannot timestamp: unexpected PKIStatusInfo.');
        }
        $statusValue = Der::children($kids[0]['content'])[0] ?? null;
        $code = $statusValue === null ? -1 : (int) hexdec(bin2hex($statusValue['content']));
        if (!in_array($code, self::STATUS_GRANTED, true) || !isset($kids[1])) {
            throw new RuntimeException("Timestamp authority refused the request (status $code).");
        }

        $token = $kids[1]['raw'];
        // The token embeds the request's imprint and nonce in its TSTInfo. Finding both is a cheap
        // check that the authority answered this request, not a replayed or unrelated one.
        if (!str_contains($token, $hash) || !str_contains($token, $nonce)) {
            throw new RuntimeException('Timestamp authority reply does not match the request.');
        }

        return $token;
    }

    /**
     * @param  array<int,array{tag:int,content:string,raw:string}>  $nodes
     * @return array{tag:int,content:string,raw:string}
     */
    private static function only(array $nodes, int $tag, string $what): array
    {
        if (count($nodes) !== 1 || $nodes[0]['tag'] !== $tag) {
            throw new RuntimeException("Cannot timestamp: unexpected $what.");
        }

        return $nodes[0];
    }

    /**
     * @param  array<int,array{tag:int,content:string,raw:string}>  $nodes
     * @return array{0:array,1:array}
     */
    private static function pair(array $nodes, string $what): array
    {
        if (count($nodes) !== 2 || $nodes[1]['tag'] !== 0xA0) {
            throw new RuntimeException("Cannot timestamp: unexpected $what.");
        }

        return [$nodes[0], $nodes[1]];
    }
}
