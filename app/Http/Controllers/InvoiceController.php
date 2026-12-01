<?php

namespace App\Http\Controllers;

use Log;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\App;
use App\Helpers\PDF;
use App\Helpers\Storage;
use App\Helpers\Email;
use App\Helpers\FileName;
use App\Helpers\Delivery;
use App\Helpers\NumberFormat;
use App\Helpers\LogoNotFetched;
use App\Helpers\RemoteLogo;
use App\Rules\HttpsUrl;
use App\Rules\NumberFormatExample;
use App\Rules\OtherField;
use App\Rules\PublicUrl;
use App\Rules\Base64Image;
use App\Rules\PublicHttpUrl;

class InvoiceController extends Controller
{
    // A price x quantity above this loses cents in a double (exact up to about 9e15).
    private const MAX_LINE_AMOUNT = 1e15;

    private const DEFAULT_DECIMALS = 2;

    // FTP is a line protocol: USER, PASS and CWD send these values verbatim followed by CRLF, so a CR
    // or LF inside one would start a second command. Lengths are in characters.
    // A DNS name is at most 253 characters.
    private const FTP_MAX_HOST_LENGTH = 253;
    // Common server limits for a login name sit at 255 or below.
    private const FTP_MAX_USERNAME_LENGTH = 255;
    // Room for long generated tokens and passphrases without allowing megabytes on the wire.
    private const FTP_MAX_PASSWORD_LENGTH = 1024;
    // PATH_MAX on Linux.
    private const FTP_MAX_PATH_LENGTH = 4096;
    // Host: no whitespace, no control character (NUL to space, DEL).
    private const FTP_HOST_PATTERN = '/\A[^\x00-\x20\x7F]+\z/';
    // Username and path: no control character (NUL to US, DEL). Spaces are legal.
    private const FTP_NO_CONTROL_PATTERN = '/\A[^\x00-\x1F\x7F]+\z/';
    // Password: only NUL, CR and LF are refused, so tabs and any printable character stay usable.
    private const FTP_PASSWORD_PATTERN = '/\A[^\x00\r\n]+\z/';

    // File name part used when an invoice id has no character left to build one from (id "...", "///").
    private const FALLBACK_FILE_ID = 'unnamed';

    // Status of a request where at least one requested delivery channel failed. The body still lists
    // every channel result, so the caller can tell which channel failed and which succeeded.
    private const DELIVERY_FAILED_STATUS = 502;

    public function generate(Request $request)
    {
        // Webhook and Zapier receive the request as the caller sent it: the instance-wide delivery
        // settings merged below hold credentials (FTP password...) that must not leave the server.
        $requestData = $request->all();

        // Before the switch check, so a malformed channel gets the same error in both modes.
        if ($shapeErrors = Delivery::nonObjectChannelErrors($requestData)) {
            return response()->json($shapeErrors, 422);
        }

        if (!Delivery::perRequestEnabled() && ($channels = Delivery::channelsInBody($requestData))) {
            return response()->json([
                'delivery' => ['Delivery settings in the request body are disabled on this instance: ' . implode(', ', $channels)],
            ], 422);
        }

        $data = Delivery::withDefaults($requestData);

        if ($envErrors = Delivery::envDeliveryErrors($requestData, $data)) {
            return response()->json($envErrors, 422);
        }

        // A webhook URL that the request body itself carries must be https. A null counts as absent
        // (Delivery::withDefaults drops it), so the URL then comes from DELIVERY_WEBHOOK_URL, which the
        // operator chose and may be plain http (e.g. an internal host).
        $bodySuppliesWebhookUrl = data_get($requestData, 'webhook.url') !== null;
        $webhookUrlRules = $bodySuppliesWebhookUrl
            ? ['bail', 'nullable', 'string', 'max:4096', 'url:https', 'active_url']
            : 'nullable|string|max:4096|active_url';

        $validator = Validator::make($data, [
            // required
            'id' => 'required|string|max:255',
            'currency' => 'required|string|max:5',
            'lang' => 'required|string|in:en,es',
            'date' => 'required|integer|min:0|max:2147483647',
            'due_date' => 'required|integer|min:0|max:2147483647',
            'paid' => 'nullable|boolean',
            'payment_link' => ['nullable', 'string', 'max:2048', new HttpsUrl(), 'active_url'],

            // optional
            'purchase_order' => 'nullable|string|max:255',
            'decimals' => 'nullable|integer|min:0|max:10',
            'number_format' => ['nullable', 'string', new NumberFormatExample()],
            'notes' => 'nullable|string|max:65535',

            // items
            'items' => 'required|array|min:1|max:500',
            'items.*.title' => 'required|string|min:3|max:255',
            'items.*.description' => 'nullable|string|min:3|max:255',
            'items.*.price' => 'required|numeric|min:0|max:1000000000',
            'items.*.quantity' => 'nullable|numeric|min:0|max:1000000000',
            'items.*.tax' => 'required|numeric|min:0|max:100',

            // customer
            'customer.summary' => 'required|string|min:2|max:255',
            'customer.address_line_1' => 'required|string|min:1|max:255',
            'customer.address_line_2' => 'nullable|string|min:1|max:255',
            'customer.address_line_3' => 'nullable|string|min:1|max:255',
            'customer.address_line_4' => 'nullable|string|min:1|max:255',
            'customer.phone' => 'nullable|string|min:3|max:255',
            'customer.email' => 'nullable|email|min:3|max:255',
            'customer.siret' => 'nullable|string|min:3|max:255',    // @Deprecated
            'customer.other' => 'nullable|array|max:50',
            'customer.other.*' => ['nullable', new OtherField],

            // company
            'company.summary' => 'required|string|min:2|max:255',
            'company.address_line_1' => 'required|string|min:1|max:255',
            'company.address_line_2' => 'nullable|string|min:1|max:255',
            'company.address_line_3' => 'nullable|string|min:1|max:255',
            'company.address_line_4' => 'nullable|string|min:1|max:255',
            'company.phone' => 'nullable|string|min:3|max:255',
            'company.email' => 'nullable|email|min:3|max:255',
            // Removed field: refused rather than ignored, so the caller does not get an invoice without its logo.
            'company.logo' => 'prohibited',
            // bail: the size check must stop the request before the rule resolves the host.
            'company.logo_url' => ['bail', 'nullable', 'string', 'max:2048', new PublicHttpUrl],
            // bail: the size check must stop the request before the rule decodes the image.
            'company.logo_b64' => ['bail', 'nullable', 'string', 'max:2800000', new Base64Image(['png', 'jpg', 'jpeg', 'gif', 'bmp'])],
            'company.siret' => 'nullable|string|min:3|max:255',    // @Deprecated
            'company.other' => 'nullable|array|max:50',
            'company.other.*' => ['nullable', new OtherField],

            // send pdf by email through the server SMTP config (MAIL_* env vars) - optional
            'email.to' => 'nullable|email|max:255',
            'email.cc' => 'nullable|array|max:10',
            'email.cc.*' => 'email|max:255',
            'email.bcc' => 'nullable|array|max:10',
            'email.bcc.*' => 'email|max:255',
            'email.template' => 'nullable|string|in:default',

            // upload pdf into aws-s3 - optional. The URL only ever comes from the request body (there
            // is no instance-wide S3 destination), so its host must resolve to public addresses.
            's3.presigned_url' => ['bail', 'nullable', 'string', 'max:4096', 'active_url', new PublicUrl()],

            // upload pdf into ftp - optional
            'ftp' => 'nullable|array',
            'ftp.host' => ['bail', 'nullable', 'string', 'max:' . self::FTP_MAX_HOST_LENGTH, 'regex:' . self::FTP_HOST_PATTERN],
            'ftp.port' => 'bail|nullable|integer|min:1|max:65535',
            'ftp.ssl' => 'nullable|boolean',
            'ftp.passive' => 'nullable|boolean',
            'ftp.username' => ['bail', 'nullable', 'string', 'required_with:ftp.host', 'max:' . self::FTP_MAX_USERNAME_LENGTH, 'regex:' . self::FTP_NO_CONTROL_PATTERN],
            'ftp.password' => ['bail', 'nullable', 'string', 'required_with:ftp.host', 'max:' . self::FTP_MAX_PASSWORD_LENGTH, 'regex:' . self::FTP_PASSWORD_PATTERN],
            'ftp.path' => ['bail', 'nullable', 'string', 'required_with:ftp.host', 'max:' . self::FTP_MAX_PATH_LENGTH, 'regex:' . self::FTP_NO_CONTROL_PATTERN],

            // upload pdf into webhook - optional
            'webhook.url' => $webhookUrlRules,
            'webhook.headers' => 'nullable|array|max:20',
            'webhook.headers.*' => 'string|max:4096',

            // upload pdf into zapier hook - optional
            'zapier.zap_url' => 'nullable|string|max:4096|url|starts_with:https://hooks.zapier.com/hooks/catch/',
            'zapier.filename' => 'nullable|string|max:255',
        ], [
            'webhook.url.url' => 'The webhook.url field must be a valid https URL.',
            'company.logo.prohibited' => 'The company.logo field has been removed: use company.logo_url or company.logo_b64 instead.',
        ]);

        if ($validator->fails())
            return response()->json($validator->errors(), 422);

        if ($lineErrors = $this->lineAmountErrors($data['items']))
            return response()->json($lineErrors, 422);

        // Dompdf may not fetch anything itself: the logo reaches it as a checked data: URI. logo_url
        // wins over logo_b64 when both are sent (the template draws the first one set).
        if (isset($data['company']['logo_url'])) {
            try {
                $data['company']['logo_url'] = app(RemoteLogo::class)->fetchAsDataUri($data['company']['logo_url']);
            } catch (LogoNotFetched $e) {
                Log::warning('company.logo_url refused: ' . $e->reason);

                return response()->json(['company.logo_url' => [RemoteLogo::errorMessage()]], 422);
            }
        }

        $date = date("d M Y", $data['date']);
        $due_date = date("d M Y", $data['due_date']);
        $paid = array_key_exists('paid', $data) && $data['paid'] == true;
        $payment_link = !array_key_exists('payment_link', $data) || $data['payment_link'] == NULL ? NULL : $data['payment_link'];
        $purchase_order = !array_key_exists('purchase_order', $data) || $data['purchase_order'] == NULL ? NULL : $data['purchase_order'];
        $notes = !array_key_exists('notes', $data) || $data['notes'] == NULL ? NULL : $data['notes'];
        $decimals = !array_key_exists('decimals', $data) || $data['decimals'] === NULL ? self::DEFAULT_DECIMALS : (int) $data['decimals'];
        
        $number_format = NumberFormat::resolve($data['number_format'] ?? NULL);

        $lang = $data['lang'];
        App::setLocale($lang);

        $sub_total = 0;
        $tax_total = 0;
        foreach ($data['items'] as $i => $item) {
            if (!isset($item['quantity']))
                $data['items'][$i]['quantity'] = 1;

            $tax_rate = $item['tax'] == NULL ? 0 : $item['tax'];
            $amount = round($item['price'] * $data['items'][$i]['quantity'], $decimals);
            $tax = round($amount * $tax_rate / 100, $decimals);

            $data['items'][$i]['total'] = $amount;
            $sub_total += $amount;
            $tax_total += $tax;
        }

        $total = $sub_total + $tax_total;

        $pdf = new PDF(
            $data['id'],
            $data['currency'],
            $data['lang'],
            $date,
            $due_date,
            $paid,
            $payment_link,
            $purchase_order,
            $notes,
            $data['items'],
            $data['customer'],
            $data['company'],
            $sub_total,
            $tax_total,
            $total,
            $decimals,
            $number_format
        );

        $doc = $pdf->build('default');

		$response = [];
        // The id stays free text on the PDF and in the email; only the file name derived from it is restricted.
        $fileName = "invoice_". FileName::sanitize($data["id"], self::FALLBACK_FILE_ID) ."_" . time() .".pdf";

        if (isset($data['s3']) && isset($data['s3']['presigned_url'])) {
            $storage = new Storage($doc);
			$response['s3'] = $storage->uploadS3($data['s3']['presigned_url']);
        }

		if (isset($data['ftp']) && isset($data['ftp']['host'])) {
            $storage = new Storage($doc);
            $response['ftp'] = $storage->uploadFTP($data['ftp'], $fileName);
        }

		if (isset($data['webhook']) && isset($data['webhook']['url'])) {
            $storage = new Storage($doc);
            $response['webhook'] = $storage->uploadWebhook($data['webhook'], $fileName, $requestData);
        }

		if (isset($data['zapier']) && isset($data['zapier']['zap_url'])) {
            $storage = new Storage($doc);
            $response['zapier'] = $storage->uploadZapier($data['zapier'], $fileName, $requestData);
        }

        if (isset($data['email']) && isset($data['email']['to'])) {
            $email = new Email($doc);
            $response['email'] = $email->send(
                $data['email'],
                $fileName,
                __('messages.email_subject', ['id' => $data['id'], 'company' => $data['company']['summary']]),
                $data['company']['email'] ?? NULL,
                [
                    'id' => $data['id'],
                    'company' => $data['company']['summary'],
                    'customer' => $data['customer']['summary'],
                    'total' => NumberFormat::format($total, $decimals, $number_format),
                    'currency' => $data['currency'],
                    'due_date' => $due_date,
                    'purchase_order' => $purchase_order,
                    'payment_link' => $payment_link,
                ]
            );
        }

		if (!count($response)) {
            return response($doc, 201)->header('Content-Type', 'application/pdf');
        } else {
			return response($response, $this->deliveryFailed($response) ? self::DELIVERY_FAILED_STATUS : 201);
		}
    }

    /**
     * True unless every channel result reports success. Storage results carry `uploaded`, the email
     * result carries `sent`; a result with neither key (or a non-true value) counts as a failure,
     * so a channel can never be reported as delivered by omission.
     */
    private function deliveryFailed(array $response): bool
    {
        foreach ($response as $result) {
            if (($result['uploaded'] ?? $result['sent'] ?? false) !== true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Errors keyed by `items.<key>` for the lines whose price x quantity is not finite or above
     * MAX_LINE_AMOUNT. The per-field maximums alone allow 1e18.
     */
    private function lineAmountErrors(array $items): array
    {
        $errors = [];
        foreach ($items as $key => $item) {
            $amount = $item['price'] * ($item['quantity'] ?? 1);
            if (!is_finite($amount) || $amount > self::MAX_LINE_AMOUNT) {
                $errors["items.$key"] = ['The price times the quantity of items.' . $key . ' must not be greater than ' . number_format(self::MAX_LINE_AMOUNT, 0, '.', '') . '.'];
            }
        }

        return $errors;
    }
}
