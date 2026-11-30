<?php

namespace Tests\Unit;

use App\Helpers\Delivery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DeliveryTest extends TestCase
{
    public function testBodyFalseWinsOverEnvDefaults(): void
    {
        config(['delivery.ftp' => ['host' => 'ftp.instance.test', 'passive' => 'true', 'ssl' => 'true', 'port' => '2121']]);

        $ftp = Delivery::withDefaults(['ftp' => ['passive' => false]])['ftp'];

        $this->assertFalse($ftp['passive']);
        $this->assertSame(2121, $ftp['port']);
        $this->assertTrue($ftp['ssl']);
        $this->assertSame('ftp.instance.test', $ftp['host']);
    }

    private function envAllChannels(): void
    {
        config(['delivery' => [
            'per_request_enabled' => true,
            'ftp' => [
                'host' => 'ftp.instance.test',
                'port' => '2121',
                'ssl' => 'true',
                'passive' => 'true',
                'username' => 'env-user',
                'password' => 'env-pass',
                'path' => '/env/path',
            ],
            'webhook' => ['url' => 'https://hook.instance.test', 'headers' => '{"x-token":"env-token"}'],
            'zapier' => ['zap_url' => 'https://hooks.zapier.com/hooks/catch/1/2', 'filename' => 'env.pdf'],
            'email' => ['to' => 'ops@instance.test', 'cc' => 'cc@instance.test', 'bcc' => 'bcc@instance.test', 'template' => 'default'],
        ]]);
    }

    #[DataProvider('bodyDestinationProvider')]
    public function testBodyDestinationFieldSkipsEveryEnvDefaultOfTheChannel(string $channel, array $body): void
    {
        $this->envAllChannels();

        $this->assertSame($body, Delivery::withDefaults([$channel => $body])[$channel]);
    }

    public static function bodyDestinationProvider(): array
    {
        return [
            'ftp host only' => ['ftp', ['host' => 'ftp.customer.test']],
            'ftp path only' => ['ftp', ['path' => '/customer/path']],
            'ftp port only' => ['ftp', ['port' => 2222]],
            'ftp port zero' => ['ftp', ['port' => 0]],
            'ftp host empty string' => ['ftp', ['host' => '']],
            'ftp host empty array' => ['ftp', ['host' => []]],
            'ftp host with password' => ['ftp', ['host' => 'ftp.customer.test', 'password' => 'mine']],
            'webhook url only' => ['webhook', ['url' => 'https://hook.customer.test']],
            'zapier zap_url only' => ['zapier', ['zap_url' => 'https://hooks.zapier.com/hooks/catch/3/4']],
            'email to only' => ['email', ['to' => 'john@customer.test']],
            'email cc only' => ['email', ['cc' => ['mine@customer.test']]],
            'email bcc only' => ['email', ['bcc' => ['mine@customer.test']]],
        ];
    }

    public function testNullBodyDestinationFieldIsAbsentAndKeepsEnvDefaults(): void
    {
        $this->envAllChannels();

        $ftp = Delivery::withDefaults(['ftp' => ['host' => null, 'port' => null, 'path' => null]])['ftp'];

        $this->assertSame('ftp.instance.test', $ftp['host']);
        $this->assertSame('env-pass', $ftp['password']);
        $this->assertSame('/env/path', $ftp['path']);
    }

    public function testBodyNonDestinationFieldStillMergesEnvDefaults(): void
    {
        $this->envAllChannels();

        $data = Delivery::withDefaults([
            'ftp' => ['password' => 'mine'],
            'webhook' => ['headers' => ['x-mine' => '1']],
            'zapier' => ['filename' => 'mine.pdf'],
            'email' => ['template' => 'default'],
        ]);

        $this->assertSame(
            ['password' => 'mine', 'host' => 'ftp.instance.test', 'port' => 2121, 'ssl' => true, 'passive' => true, 'username' => 'env-user', 'path' => '/env/path'],
            $data['ftp'],
        );
        $this->assertSame(['headers' => ['x-mine' => '1'], 'url' => 'https://hook.instance.test'], $data['webhook']);
        $this->assertSame(['filename' => 'mine.pdf', 'zap_url' => 'https://hooks.zapier.com/hooks/catch/1/2'], $data['zapier']);
        $this->assertSame('ops@instance.test', $data['email']['to']);
        $this->assertSame(['cc@instance.test'], $data['email']['cc']);
    }

    #[DataProvider('emptyBodyProvider')]
    public function testEmptyBodyChannelUsesEnvDefaultsFully(array $data): void
    {
        $this->envAllChannels();

        $ftp = Delivery::withDefaults($data)['ftp'];

        $this->assertSame(
            ['host' => 'ftp.instance.test', 'port' => 2121, 'ssl' => true, 'passive' => true, 'username' => 'env-user', 'password' => 'env-pass', 'path' => '/env/path'],
            $ftp,
        );
    }

    public static function emptyBodyProvider(): array
    {
        return ['no channel key' => [[]], 'empty channel' => [['ftp' => []]], 'null fields only' => [['ftp' => ['username' => null]]]];
    }

    public function testMalformedEnvHeadersFailEvenWhenBodySetsTheDestination(): void
    {
        config(['delivery.webhook' => ['url' => 'https://hook.instance.test', 'headers' => '{not json']]);

        $this->expectException(\UnexpectedValueException::class);

        Delivery::withDefaults(['webhook' => ['url' => 'https://hook.customer.test']]);
    }

    public function testEnvScalarsAreCastToTheTypesTheValidatorExpects(): void
    {
        config(['delivery.ftp' => ['host' => 'h', 'port' => '2121', 'ssl' => 'false', 'passive' => '1']]);

        $ftp = Delivery::withDefaults([])['ftp'];

        $this->assertSame(2121, $ftp['port']);
        $this->assertFalse($ftp['ssl']);
        $this->assertTrue($ftp['passive']);
    }

    public function testEnvHeadersAreDecodedAndBodyHeadersReplaceThemWhole(): void
    {
        config(['delivery.webhook' => ['url' => 'https://hook.example.com', 'headers' => '{"x-a":"1","x-b":"2"}']]);

        $this->assertSame(['x-a' => '1', 'x-b' => '2'], Delivery::withDefaults([])['webhook']['headers']);
        $this->assertSame(['x-c' => '3'], Delivery::withDefaults(['webhook' => ['headers' => ['x-c' => '3']]])['webhook']['headers']);
    }

    public function testUnrelatedBodyKeysAreLeftUntouched(): void
    {
        config(['delivery.email.to' => 'ops@instance.test']);

        $data = Delivery::withDefaults(['id' => 'INV-1', 'items' => [['title' => 'x']]]);

        $this->assertSame('INV-1', $data['id']);
        $this->assertSame([['title' => 'x']], $data['items']);
    }

    public function testChannelsInBodyIgnoresNullAndEmptyValues(): void
    {
        $this->assertSame([], Delivery::channelsInBody(['s3' => ['presigned_url' => null], 'ftp' => [], 'email' => null]));
        $this->assertSame(['ftp', 'email'], Delivery::channelsInBody(['ftp' => ['host' => 'h'], 'email' => ['to' => 'a@b.test'], 'id' => '1']));
    }

    #[DataProvider('falsyFieldProvider')]
    public function testChannelsInBodyCountsEveryNonNullFieldHoweverEmpty(array $data, array $expected): void
    {
        $this->assertSame($expected, Delivery::channelsInBody($data));
    }

    public static function falsyFieldProvider(): array
    {
        return [
            'empty list' => [['email' => ['bcc' => []]], ['email']],
            'empty string' => [['ftp' => ['password' => '']], ['ftp']],
            'false' => [['ftp' => ['ssl' => false]], ['ftp']],
            'zero' => [['ftp' => ['port' => 0]], ['ftp']],
            'string zero' => [['email' => ['to' => '0']], ['email']],
            'non-object false' => [['email' => false], ['email']],
            'non-object zero' => [['zapier' => 0], ['zapier']],
            'non-object empty string' => [['zapier' => ''], ['zapier']],
            'null field next to empty list' => [['email' => ['to' => null, 'cc' => []]], ['email']],
        ];
    }

    #[DataProvider('nonObjectProvider')]
    public function testNonObjectChannelIsAnError(mixed $value): void
    {
        $this->assertSame(['email' => ['The email field must be an object.']], Delivery::nonObjectChannelErrors(['email' => $value]));
    }

    public static function nonObjectProvider(): array
    {
        return [
            'false' => [false],
            'true' => [true],
            'zero' => [0],
            'one' => [1],
            'float' => [1.5],
            'empty string' => [''],
            'string' => ['x'],
            'list' => [['a@b.test']],
            'list of objects' => [[['to' => 'a@b.test']]],
        ];
    }

    public function testObjectNullAndEmptyChannelsAreNotErrors(): void
    {
        $this->assertSame([], Delivery::nonObjectChannelErrors([
            's3' => null,
            'ftp' => [],
            'webhook' => ['url' => null],
            'email' => ['to' => 'a@b.test'],
            // Not a delivery channel.
            'items' => [['title' => 'x']],
        ]));
    }

    public function testNullChannelUsesEnvDefaults(): void
    {
        $this->envAllChannels();

        $this->assertSame(['zap_url' => 'https://hooks.zapier.com/hooks/catch/1/2', 'filename' => 'env.pdf'], Delivery::withDefaults(['zapier' => null])['zapier']);
    }

    #[DataProvider('emptyNonDestinationProvider')]
    public function testEmptyNonDestinationFieldDoesNotEraseEnvValue(string $channel, array $body, string $key, mixed $envValue): void
    {
        $this->envAllChannels();

        $this->assertSame($envValue, Delivery::withDefaults([$channel => $body])[$channel][$key]);
    }

    public static function emptyNonDestinationProvider(): array
    {
        return [
            'webhook headers empty object' => ['webhook', ['headers' => []], 'headers', ['x-token' => 'env-token']],
            'ftp password empty string' => ['ftp', ['password' => ''], 'password', 'env-pass'],
            'ftp password empty array' => ['ftp', ['password' => []], 'password', 'env-pass'],
            'ftp username empty string' => ['ftp', ['username' => ''], 'username', 'env-user'],
            'zapier filename empty string' => ['zapier', ['filename' => ''], 'filename', 'env.pdf'],
            'email template null' => ['email', ['template' => null], 'template', 'default'],
            'email template empty string' => ['email', ['template' => ''], 'template', 'default'],
            'email bcc kept next to empty template' => ['email', ['template' => ''], 'bcc', ['bcc@instance.test']],
        ];
    }

    #[DataProvider('suppressedEnvProvider')]
    public function testBodyThatDropsAnEnvDestinationWithoutReplacingItIsAnError(array $body, array $expectedKeys): void
    {
        $this->envAllChannels();

        $this->assertSame($expectedKeys, array_keys(Delivery::envDeliveryErrors($body, Delivery::withDefaults($body))));
    }

    public static function suppressedEnvProvider(): array
    {
        return [
            'email bcc empty' => [['email' => ['bcc' => []]], ['email.to']],
            'email cc empty' => [['email' => ['cc' => []]], ['email.to']],
            'email bcc only' => [['email' => ['bcc' => ['mine@customer.test']]], ['email.to']],
            'email to empty string' => [['email' => ['to' => '']], ['email.to']],
            'ftp path only' => [['ftp' => ['path' => '/mine']], ['ftp.host']],
            'ftp host empty string' => [['ftp' => ['host' => '']], ['ftp.host']],
            'webhook url empty array' => [['webhook' => ['url' => []]], ['webhook.url']],
            'zapier url empty string' => [['zapier' => ['zap_url' => '']], ['zapier.zap_url']],
            'non-object channels' => [['ftp' => false, 'email' => 0], ['ftp.host', 'email.to']],
            'ftp ssl turned off' => [['ftp' => ['ssl' => false]], ['ftp.ssl']],
        ];
    }

    #[DataProvider('keptEnvProvider')]
    public function testBodyThatKeepsOrReplacesEnvDestinationsIsNotAnError(array $body): void
    {
        $this->envAllChannels();

        $this->assertSame([], Delivery::envDeliveryErrors($body, Delivery::withDefaults($body)));
    }

    public static function keptEnvProvider(): array
    {
        return [
            'no delivery' => [[]],
            'null channels' => [['ftp' => null, 'email' => null]],
            'empty channels' => [['ftp' => [], 'email' => []]],
            'null destination fields' => [['email' => ['to' => null, 'bcc' => null]]],
            'non-destination override' => [['ftp' => ['password' => 'mine'], 'webhook' => ['headers' => ['x-mine' => '1']]]],
            'complete email replacement' => [['email' => ['to' => 'john@customer.test', 'bcc' => []]]],
            'complete ftp replacement with ssl off' => [['ftp' => ['host' => 'ftp.customer.test', 'ssl' => false, 'username' => 'u', 'password' => 'p', 'path' => '/']]],
            'ftp ssl on' => [['ftp' => ['ssl' => true]]],
            'ftp ssl null' => [['ftp' => ['ssl' => null]]],
        ];
    }

    public function testBodyFtpSslFalseIsNotAnErrorWhenEnvDoesNotUseTls(): void
    {
        $this->envAllChannels();
        config(['delivery.ftp.ssl' => 'false']);
        $body = ['ftp' => ['ssl' => false]];

        $this->assertSame([], Delivery::envDeliveryErrors($body, Delivery::withDefaults($body)));
    }

    public function testIncompleteBodyDestinationIsNotAnErrorWithoutEnvDestination(): void
    {
        config(['delivery' => ['ftp' => [], 'webhook' => [], 'zapier' => [], 'email' => ['bcc' => 'archive@instance.test']]]);
        $body = ['email' => ['bcc' => []], 'ftp' => ['path' => '/mine']];

        // Without DELIVERY_EMAIL_TO the env BCC alone never delivered anything.
        $this->assertSame([], Delivery::envDeliveryErrors($body, Delivery::withDefaults($body)));
    }
}
