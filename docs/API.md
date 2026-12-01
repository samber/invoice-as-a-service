# API reference

Endpoint: `POST /api/invoice/generate`, JSON body. See the [README](../README.md) for a quick start.

## Authentication

Authentication is optional and off by default. When the operator sets the `API_TOKEN` environment variable, every `/api` request must send that token in the `Authorization` header:

```sh
curl "https://invoice-as-a-service.example.com/api/invoice/generate" \
  -X POST -H "content-type: application/json" \
  -H "Authorization: Bearer $API_TOKEN" \
  -d '{...}'
```

- The scheme is `Bearer`, in any case (`bearer` works too). The token is case-sensitive.
- The token is only read from this header, never from the query string, the body or a cookie.
- A missing, malformed or wrong token returns HTTP 401 with `WWW-Authenticate: Bearer` and the body `{"message": "Unauthenticated."}`. Rejected requests count against the rate limit.
- `API_TOKEN` unset, empty or whitespace-only: no authentication, the API is open. Whitespace around the value is ignored.
- Browser frontends send the same header. A token shipped in frontend code is visible to every user, so use the token for server-to-server calls.

## Full example

Every property, with every destination. Each destination object is optional: remove the ones you do not use. The credentials and URLs are placeholders.

```sh
curl "https://invoice-as-a-service.cleverapps.io/api/invoice/generate" \
  -X POST -H "content-type: application/json" \
  -o invoice.pdf \
  -d '{
    "id": "42",
    "currency": "€",
    "lang": "en",
    "date": 1520852472,
    "due_date": 1521457272,
    "paid": false,
    "payment_link": "https://apple.com/user/invoices/42/pay",
    "purchase_order": "PO-2018-0042",
    "decimals": 2,
    "notes": "Payment due within 30 days.",
    "items": [
      {
        "title": "'Growth' plan Apple.com",
        "description": "1 year subscription",
        "price": 42,
        "quantity": 1,
        "tax": 20
      },
      {
        "title": "Priority support",
        "description": "Extra seats, billed per seat",
        "price": 12.5,
        "quantity": 2,
        "tax": 20
      }
    ],
    "customer": {
      "summary": "John Doe",
      "address_line_1": "Baxter Building, 42nd street, Madison Avenue",
      "address_line_2": "Manhattan, NY, 11234",
      "address_line_3": "United States",
      "address_line_4": "Earth",
      "phone": "1-888-548-0034",
      "email": "john@gmail.com"
    },
    "company": {
      "summary": "Apple",
      "address_line_1": "123, place de Bretagne",
      "address_line_2": "44000 Nantes",
      "address_line_3": "France",
      "address_line_4": "Earth",
      "phone": "1-888-548-0034",
      "email": "billing@apple.com",
      "logo_url": "https://raw.githubusercontent.com/samber/invoice-as-a-service/master/apple-logo.png",
      "other": [
        "EMEA office",
        {
          "title": "Business hours",
          "content": "9am - 6pm"
        }
      ]
    },
    "s3": {
      "presigned_url": "https://my-bucket.s3.eu-central-1.amazonaws.com/invoice-42.pdf?X-Amz-Signature=xxxx"
    },
    "ftp": {
      "host": "ftp.example.com",
      "username": "ftpuser",
      "password": "change-me",
      "path": "/var/html/share/"
    },
    "webhook": {
      "url": "https://webhook.example.com/invoice/store",
      "headers": {
        "x-token": "change-me"
      }
    },
    "zapier": {
      "zap_url": "https://hooks.zapier.com/hooks/catch/xxxxxxx/yyyyyy",
      "filename": "invoice-42.pdf"
    },
    "email": {
      "to": "john@gmail.com",
      "cc": [
        "accounting@gmail.com"
      ]
    }
  }'
```

## Request properties

| Property           | Type    | Required | Description                                                                                                                                | Example                                               |
| ------------------ | ------- | :------: | ------------------------------------------------------------------------------------------------------------------------------------------ | ----------------------------------------------------- |
| **id**             | string  |   yes    | Your invoice reference                                                                                                                     | "42"                                                  |
| **currency**       | string  |   yes    | Your billing currency                                                                                                                      | "€"                                                   |
| **lang**           | string  |   yes    | Invoice language: `en` or `es`                                                                                                             | "en"                                                  |
| **date**           | integer |   yes    | Timestamp of invoice creation date                                                                                                         | 1520852472                                            |
| **due_date**       | integer |   yes    | Timestamp of invoice due date                                                                                                              | 1521457272                                            |
| **paid**           | boolean |    no    | Adding a "paid" image (default: false)                                                                                                     | false                                                 |
| **payment_link**   | string  |    no    | Payment link: an `https` URL with a resolvable ASCII host (punycode for IDN), no credentials, up to 2048 characters                        | "https://<span></span>apple.com/user/invoices/42/pay" |
| **purchase_order** | string  |    no    | Customer purchase order reference, shown in the invoice header                                                                             | "PO-2018-0042"                                        |
| **decimals**       | integer |    no    | Number decimals for prices, 0 to 10 (default: 2)                                                                                           | 2                                                     |
| **number_format**  | string  |    no    | How numbers are printed, as an example of 1234.56 (default: `INVOICE_NUMBER_FORMAT`, else "1,234.56"). See [Number format](#number-format) | "1.234,56"                                            |
| **notes**          | string  |    no    | Terms, conditions or anything you have to write in order to edit a valid invoice.                                                          | "Lorem ipsum dolor sit amet."                         |
| **items**          | array   |   yes    | List of items                                                                                                                              | [ Item(...), Item(...) ]                              |
| **customer**       | object  |   yes    | Customer infos                                                                                                                             | Customer(...)                                         |
| **company**        | object  |   yes    | Company infos                                                                                                                              | Company(...)                                          |
| **s3**             | object  |    no    | AWS S3 invoice upload                                                                                                                      | S3Upload(...)                                         |
| **ftp**            | object  |    no    | FTP invoice upload                                                                                                                         | FTPUpload(...)                                        |
| **webhook**        | object  |    no    | Webhook invoice upload                                                                                                                     | WebhookUpload(...)                                    |
| **zapier**         | object  |    no    | Zapier invoice upload                                                                                                                      | ZapierUpload(...)                                     |
| **email**          | object  |    no    | Send the invoice by email                                                                                                                  | Email(...)                                            |

### Item

| Property        | Type   | Required | Description                              | Example                   |
| --------------- | ------ | :------: | ---------------------------------------- | ------------------------- |
| **title**       | string |   yes    | Product or service name                  | "'Growth' plan Apple.com" |
| **description** | string |    no    | Product or service description           | "1 year subscription"     |
| **price**       | float  |   yes    | Product or service price                 | 42                        |
| **quantity**    | float  |    no    | Product or service quantity (default: 1) | 1                         |
| **tax**         | float  |   yes    | Tax rate, in percent                     | 20                        |

### Customer

| Property               | Type                              | Required | Description                          | Example                                        |
| ---------------------- | --------------------------------- | :------: | ------------------------------------ | ---------------------------------------------- |
| **summary**            | string                            |   yes    | Organisation or customer name        | "John Doe"                                     |
| **address_line_1**     | string                            |   yes    | Customer address, line 1             | "Baxter Building, 42nd street, Madison Avenue" |
| **address_line_2**     | string                            |    no    | Customer address, line 2             | "Manhattan, NY, 11234"                         |
| **address_line_3**     | string                            |    no    | Customer address, line 3             | "United States"                                |
| **address_line_4**     | string                            |    no    | Customer address, line 4             | "Earth"                                        |
| **phone**              | string                            |    no    | Customer phone number                | "1-888-548-0034"                               |
| **email**              | string                            |    no    | Customer email address               | "john@gmail.com"                               |
| **siret** (deprecated) | string                            |    no    | French company identification number | "539 138 107 00021"                            |
| **other**              | array of mixed string and Other() |    no    | Customer additional infos            | [ String, Other(), ... ]                       |

### Company

| Property               | Type                              | Required | Description                               | Example                                   |
| ---------------------- | --------------------------------- | :------: | ----------------------------------------- | ----------------------------------------- |
| **summary**            | string                            |   yes    | Your organisation name                    | "Apple"                                   |
| **address_line_1**     | string                            |   yes    | Company address, line 1                   | "123, place de Bretagne"                  |
| **address_line_2**     | string                            |    no    | Company address, line 2                   | "44000 Nantes"                            |
| **address_line_3**     | string                            |    no    | Company address, line 3                   | "France"                                  |
| **address_line_4**     | string                            |    no    | Company address, line 4                   | "Earth"                                   |
| **phone**              | string                            |    no    | Company phone number                      | "1-888-548-0034"                          |
| **email**              | string                            |    no    | Company email address                     | "billing@apple.com"                       |
| **logo_url**           | string                            |    no    | URL of your company logo                  | "https://<span></span>acme.corp/logo.png" |
| **logo_b64**           | string                            |    no    | Base64 encoded image of your company logo | "data:image/png;base64,........."         |
| **siret** (deprecated) | string                            |    no    | French company identification number      | "539 138 107 00021"                       |
| **other**              | array of mixed string and Other() |    no    | Company additional infos                  | [ String, Other(), ... ]                  |

### Logo

Send the logo either as a URL (`logo_url`) or inline (`logo_b64`). When both are set, `logo_url` is used and `logo_b64` is only validated.

`logo_url` is downloaded by the server before the PDF is rendered, then embedded in the PDF. The PDF renderer itself never fetches a URL.

- The URL must be `http` or `https` and its host must resolve only to public addresses, at validation and again at download time. The connection goes only to the addresses that passed the check.
- Redirects are not followed: the server must answer the URL itself with HTTP 200.
- `https` certificates are verified.
- The download is abandoned after 10 seconds in total, and after 2,000,000 bytes, whatever `Content-Length` says.
- The bytes must be a PNG, JPEG, GIF or BMP image of at most 2000 x 2000 pixels that decodes completely. The type is read from the bytes: the `Content-Type` header and the file extension are ignored. SVG is not supported, nor is any other format.

Any failure (host not public or not resolvable, redirect, timeout, connection error, 4xx or 5xx answer, body too large, not an allowed image) returns HTTP 422 with one generic message under `company.logo_url`. The message names no host or address and repeats nothing the remote server sent. No PDF is generated, even when `logo_b64` is also set.

`logo_b64` follows the same image rules (PNG, JPEG, GIF or BMP bytes, at most 2000 x 2000 pixels) behind a `data:image/png;base64,` (or `jpg`, `jpeg`, `gif`, `bmp`) prefix.

The `logo` field was removed. A request that still sends a non-empty `company.logo` returns HTTP 422 with the error under `company.logo`: send the image with `logo_url` or `logo_b64` instead.

### customer.other[].* and company.other[].*

`customer.other` and `company.other` fields are arrays of mixed type: simple string or the following object:

| Property    | Type   | Required | Description | Example          |
| ----------- | ------ | :------: | ----------- | ---------------- |
| **title**   | string |   yes    | Field name  | "Twitter handle" |
| **content** | string |   yes    | Field value | "@foobar"        |

### Number format

`number_format` is an example of the number 1234.56. The invoice and the email print every number the same way:

| `number_format`        | Output                           |
| ---------------------- | -------------------------------- |
| `"1,234.56"` (default) | 1,234.56                         |
| `"1.234,56"`           | 1.234,56                         |
| `"1 234,56"`           | 1 234,56 (narrow no-break space) |
| `"1'234.56"`           | 1'234.56                         |
| `"1234.56"`            | 1234.56                          |
| `"1234,56"`            | 1234,56                          |

- The digits must be `1`, `234` and `56`. The decimal separator is `.` or `,`. The thousands separator is optional, is any single character that is not a letter or digit, and must differ from the decimal separator.
- The number of decimals comes from `decimals`, not from the example.
- An invalid example is rejected with a 422.
- Operators set the default for every request with the `INVOICE_NUMBER_FORMAT` environment variable (see `.env.dist`). An invalid value is ignored, logged, and replaced by "1,234.56".

### S3 upload

| Property          | Type   | Required | Description                 | Example                                                                                                                                                                                                                                     |
| ----------------- | ------ | :------: | --------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **presigned_url** | string |    no    | Presigned AWS S3 upload url | "https://<span></span>my-bucket.s3.eu-central-1.amazonaws.com/201807250018--foobar@example.com.pdf?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=xxxx&X-Amz-Date=xxxx&X-Amz-Expires=xxxx&X-Amz-Signature=xxxx&X-Amz-SignedHeaders=host" |

The `presigned_url` host must resolve, and every address it resolves to must be public. A host that is, or resolves to, a loopback, private, link-local (including the cloud metadata address `169.254.169.254`), carrier-grade NAT, multicast, reserved or documentation address returns HTTP 422 with the error under `s3.presigned_url`. The same applies to IPv6 forms that embed such an IPv4 address (`::ffff:127.0.0.1`), to `localhost` and its subdomains, and to numeric host spellings such as `2130706433` or `0x7f.1`. There is no instance-wide S3 destination (see [Instance-wide delivery settings](#instance-wide-delivery-settings)), so this rule applies to every S3 upload.

At upload time the host is resolved and checked again, and the connection goes only to the addresses that passed the check. The host name is still used for TLS and the `Host` header. When that check fails, the call returns HTTP 502 with `{"s3": {"uploaded": false, "reason": "Host not allowed", "message": "The S3 URL is not allowed."}}`.

The PDF is sent as the raw body of a `PUT` request with `Content-Type: application/pdf`, so the stored object is the PDF file itself. If the presigned URL was signed for a different content type (a `ContentType` other than `application/pdf` in the signing parameters), S3 rejects the upload with a signature mismatch (HTTP 403) and the delivery fails. Sign the URL for `application/pdf` or without a content type.

Redirects are not followed. A 3xx answer is a failed upload: `{"s3": {"uploaded": false, "reason": "Temporary Redirect", "message": "HTTP 307 Temporary Redirect"}}`. The `Location` header is not returned. S3 can answer 307 for a short time after a bucket is created; retry later or presign the URL against the bucket's regional endpoint.

When S3 cannot be reached (connection refused, DNS or TLS failure, timeout), `reason` is `Connection failed` and `message` is `The S3 URL could not be reached.`. When S3 answers with a 4xx or 5xx status, `reason` is the reason phrase of the answer and `message` holds the lines of the answer.

### FTP upload

| Property     | Type    | Required | Description                                                            | Example            |
| ------------ | ------- | :------: | ---------------------------------------------------------------------- | ------------------ |
| **host**     | string  |   yes    | The host, IP Address of the server                                     | "ftp.example.com"  |
| **username** | string  |   yes    | The ftp username to connect                                            | "john"             |
| **password** | string  |   yes    | The ftp password of the user you are trying to connect                 | "test1234"         |
| **port**     | integer |    no    | The port used to connect, default is 21.                               | 21                 |
| **ssl**      | boolean |    no    | If the connection supports SSL mention that here, default is false.    | true               |
| **passive**  | boolean |    no    | If it should use a passive connection, default is true.                | true               |
| **path**     | string  |   yes    | The full path on the server where you want the invoice to be uploaded. | "/home/john/share" |

Limits. A value that breaks one returns HTTP 422 with the error under the key of the field (`ftp.host`...), and no FTP connection is opened. Lengths count characters.

| Field        | Type    | Limit                                                                                                     |
| ------------ | ------- | --------------------------------------------------------------------------------------------------------- |
| **ftp**      | object  | Must be an object.                                                                                        |
| **host**     | string  | 1 to 253 characters (DNS name limit). No whitespace and no control character (NUL to space, DEL).         |
| **port**     | integer | 1 to 65535. A numeric string such as `"21"` is accepted.                                                  |
| **ssl**      | boolean | `true`, `false`, `1`, `0`, `"1"` or `"0"`. Text such as `"yes"` or `"false"` is refused.                  |
| **passive**  | boolean | Same values as `ssl`.                                                                                     |
| **username** | string  | 1 to 255 characters. No control character (NUL to US, DEL). Spaces are allowed.                           |
| **password** | string  | 1 to 1024 characters. No NUL, CR or LF: FTP is line based, so a line break would inject a second command. |
| **path**     | string  | 1 to 4096 characters (`PATH_MAX`). No control character (NUL to US, DEL). Spaces are allowed.             |

Other keys inside `ftp` are ignored. The same limits apply to the values set with the `DELIVERY_FTP_*` variables: they are checked after the merge with the request, so a request that uses an invalid environment value fails with HTTP 422 instead of reaching the FTP server.

### Webhook upload

| Property    | Type   | Required | Description                                         | Example                                     |
| ----------- | ------ | :------: | --------------------------------------------------- | ------------------------------------------- |
| **url**     | string |   yes    | The https URL of the destination webhook            | "https://webhook.example.com/invoice/store" |
| **headers** | object |    no    | These headers will be inserted into webhook request | { "x-token": "very-secret-token" }          |

A `url` sent in the request body must use the `https` scheme (the scheme is not case sensitive) and its host must resolve. Any other value, such as `http://`, `ftp://`, `file://`, `javascript:` or a URL without scheme, returns HTTP 422 with the error under `webhook.url`. A `url` set by the operator with `DELIVERY_WEBHOOK_URL` is not restricted to `https`: `http://internal-host/hook` is accepted. A request that sends `"url": null` or `"url": ""` sends no URL, so the operator's URL applies.

The response is JSON, like other destinations. On success it is `{"webhook": {"uploaded": true, "path": "<url>", "method": "POST"}}`. When the remote server answers with an HTTP error status, the call returns HTTP 502 with `{"webhook": {"uploaded": false, "reason": "Bad Gateway", "message": "HTTP 502 Bad Gateway"}}`: the status code and its standard reason phrase, nothing else. The body and headers of the remote answer are never returned. When the remote server cannot be reached, `reason` is `Connection failed` and `message` is `The webhook could not be reached.`.

### Zapier upload

| Property     | Type   | Required | Description                                     | Example                                               |
| ------------ | ------ | :------: | ----------------------------------------------- | ----------------------------------------------------- |
| **zap_url**  | string |   yes    | URL of Zapier Hook                              | "https://hooks.zapier.com/hooks/catch/xxxxxxx/yyyyyy" |
| **filename** | string |    no    | Filename that will be provided into Zapier Hook | "invoice-42.pdf"                                      |

Redirects are not followed: a 3xx answer from the hook is a failed delivery, reported as `{"zapier": {"uploaded": false, "reason": "Found", "message": "HTTP 302 Found"}}` without the `Location` header.

### Email

The PDF is attached to an email sent through the server's SMTP account. SMTP credentials are never part of the request: the operator sets them with the `MAIL_*` environment variables (see `.env.dist`). Subject and body are fixed server side and translated according to `lang`. `Reply-To` is `company.email` when set.

| Property     | Type   | Required | Description                                        | Example                  |
| ------------ | ------ | :------: | -------------------------------------------------- | ------------------------ |
| **to**       | string |    no    | Recipient address. The email is skipped when empty | "john@gmail.com"         |
| **cc**       | array  |    no    | Up to 10 copy recipients                           | ["accounting@gmail.com"] |
| **bcc**      | array  |    no    | Up to 10 blind copy recipients                     | ["archive@apple.com"]    |
| **template** | string |    no    | Email template name (default: "default")           | "default"                |

The response is JSON, like other destinations: `{"email": {"sent": true, "message": null, "recipients": [...]}}`. A mail failure returns `sent: false` and the error `message`, with HTTP 502.

### Instance-wide delivery settings

By default every destination is configured per request, in the JSON body. An operator can also configure destinations for the whole instance with `DELIVERY_*` environment variables, and lock the request body out of delivery entirely.

```sh
# Run every invoice through this FTP server and this mailbox, whatever the request says
DELIVERY_FTP_HOST=ftp.example.com
DELIVERY_FTP_USERNAME=john
DELIVERY_FTP_PASSWORD=test1234
DELIVERY_FTP_PATH=/home/john/share
DELIVERY_EMAIL_TO=accounting@example.com

# Reject any `s3`, `ftp`, `webhook`, `zapier` or `email` object in the request body
PER_REQUEST_STORAGE_ENABLED=false
```

| Variable                                                                            | Default | Description                                                                                                                                                                                                                                                                                        |
| ----------------------------------------------------------------------------------- | ------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `PER_REQUEST_STORAGE_ENABLED`                                                       | `true`  | When `false`, a request carrying `s3`, `ftp`, `webhook`, `zapier` or `email` values is rejected with HTTP 422 and only the instance destinations run. Unset or empty keeps it enabled. Any value other than `true`/`1`/`on`/`yes` disables it, so a typo locks the instance instead of opening it. |
| `DELIVERY_FTP_HOST`, `_PORT`, `_SSL`, `_PASSIVE`, `_USERNAME`, `_PASSWORD`, `_PATH` | unset   | Same fields as [FTP upload](#ftp-upload).                                                                                                                                                                                                                                                          |
| `DELIVERY_WEBHOOK_URL`, `DELIVERY_WEBHOOK_HEADERS`                                  | unset   | Same fields as [Webhook upload](#webhook-upload). Headers are a JSON object: `{"x-token":"secret"}`. Invalid JSON fails every request with HTTP 500.                                                                                                                                               |
| `DELIVERY_ZAPIER_URL`, `DELIVERY_ZAPIER_FILENAME`                                   | unset   | `zap_url` and `filename` of [Zapier upload](#zapier-upload).                                                                                                                                                                                                                                       |
| `DELIVERY_EMAIL_TO`, `_CC`, `_BCC`, `_TEMPLATE`                                     | unset   | Same fields as [Email](#email). `CC` and `BCC` are comma-separated. SMTP credentials stay in the `MAIL_*` variables.                                                                                                                                                                               |

How settings combine:

- A destination runs when its key field is set, either in the environment or in the request: `ftp.host`, `webhook.url`, `zapier.zap_url`, `email.to`, `s3.presigned_url`.
- A request that sets a destination field of a destination gets none of that destination's environment values, so it must send every field it needs:
  - FTP: `host`, `port` or `path`. A request with only `ftp.host` returns HTTP 422 because `username`, `password` and `path` are missing.
  - Webhook: `url`. The environment `headers` are not sent.
  - Zapier: `zap_url`.
  - Email: `to`, `cc` or `bcc`. The environment recipients get nothing. A request without `to` sends no email; when `DELIVERY_EMAIL_TO` is set, it returns HTTP 422 instead (see below).
- Other request fields win over the environment value of the same field, and the other environment fields still apply: a request that sends only `ftp.password` reuses the instance host, port, username and path, and a request that sends only `webhook.headers` reuses the instance URL.
- A list or object field (`email.cc`, `webhook.headers`) is replaced as a whole, never appended.
- A `null` field in the request counts as absent, and so does an empty string (`""`). An empty list or object (`[]`, `{}`) counts as absent too, except in a destination field: `"webhook": {"headers": {}}` keeps the environment headers, while `"email": {"bcc": []}` sets a destination. `false` and `0` are real values: `"port": 0` is a destination field.
- Blank environment variables count as unset.
- Merged settings go through the same validation as a request body, so an invalid environment value returns HTTP 422.
- There is no S3 variable: a presigned URL is signed for a single object, so it only makes sense per request.
- With an environment destination configured, every invoice is delivered to it, except when the request sets its own destination for that channel.
- Environment FTP login, webhook headers and email recipients are only used with the environment destination of the same channel.
- The `request` field that Webhook and Zapier receive is the request body as the caller sent it, without the instance settings.

What a request cannot do: it can add a destination or replace one, but it can never skip an environment destination and still succeed.

- A destination value (`s3`, `ftp`, `webhook`, `zapier`, `email`) that is not an object or `null` (`false`, `0`, `true`, `"x"`, `["a@example.com"]`) returns HTTP 422 with the error `The <destination> field must be an object.`, whether `PER_REQUEST_STORAGE_ENABLED` is on or off. `null`, `{}` and `[]` count as absent.
- Empty values of fields that are not destination fields do not erase environment values (see above).
- A request that sets a destination field replaces the whole environment destination of that channel. When the environment configures that channel, the request must then send the key field (`ftp.host`, `webhook.url`, `zapier.zap_url`, `email.to`), or it returns HTTP 422 under that field: `{"email": {"bcc": []}}` alone fails instead of mailing nobody.
- A request that keeps the environment FTP server cannot send `"ssl": false` when `DELIVERY_FTP_SSL` is true (HTTP 422 under `ftp.ssl`): the environment login would travel in clear. A request with its own FTP destination may turn TLS off.
- With `PER_REQUEST_STORAGE_ENABLED=false`, a destination holding any field that is not `null`, even `[]`, `false` or `0`, returns HTTP 422 under `delivery`.

## Response status

| Status | Meaning                                                                                                                                      |
| ------ | -------------------------------------------------------------------------------------------------------------------------------------------- |
| 201    | The invoice was generated and, when delivery channels ran, every one of them succeeded. No channel: the body is the PDF (`application/pdf`). |
| 502    | The invoice was generated but at least one delivery channel that ran failed (`uploaded: false` or `sent: false`).                            |
| 422    | Validation error. Nothing is generated or delivered.                                                                                         |

- With at least one delivery channel (in the request body or configured by the operator), the body is JSON with one entry per channel that ran, and the PDF itself is not returned. Success and failure return the same body shape; only the status differs.
- With a 502, read the per-channel results to see which channel failed and which succeeded. A channel result with neither `uploaded: true` nor `sent: true` counts as a failure.
- Delivery is not transactional. After a partial failure (for example S3 succeeded and FTP failed) the channels that succeeded keep the file. Retrying the whole request sends the file again to those channels, which can create duplicate deliveries: retry with only the failed channels in the body, or deduplicate on the receiving side.
- Clients that treated 201 as "invoice generated" must also handle 502: the invoice was generated, but not delivered everywhere.

## Limits

Requests above a limit fail and nothing is generated or delivered.

| Field                                                         | Limit                                                                                                                      |
| ------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------- |
| Request body                                                  | up to 8 MB (PHP `post_max_size`); larger requests get HTTP 413                                                             |
| Requests per client                                           | 120 per minute                                                                                                             |
| `items`                                                       | 1 to 500 items                                                                                                             |
| `items[].price`, `items[].quantity`                           | 0 to 1,000,000,000                                                                                                         |
| `items[].tax`                                                 | 0 to 100                                                                                                                   |
| `items[].price` x `items[].quantity` (quantity defaults to 1) | at most 1,000,000,000,000,000 (1e15) per item                                                                              |
| `customer.other`, `company.other`                             | up to 50 entries; a string entry or an entry `content` of up to 2,000 characters; an entry `title` of up to 255 characters |
| `company.logo_b64`                                            | up to 2,800,000 characters including the `data:image/...;base64,` prefix; image of at most 2000 x 2000 pixels              |
| `company.logo_url`                                            | up to 2,048 characters                                                                                                     |
| `s3.presigned_url`, `webhook.url`, `zapier.zap_url`           | up to 4,096 characters                                                                                                     |
| `webhook.headers`                                             | up to 20 headers; each value is a string of up to 4,096 characters                                                         |
| `zapier.filename`                                             | up to 255 characters                                                                                                       |

- A request above any other limit returns HTTP 422 with the usual error object, one key per field: `{"items": ["..."]}`. The `items[].price x quantity` limit is reported on the key of the item, for example `items.2`.
- More than 120 requests per minute from one client return HTTP 429. Requests rejected with 401 count against the limit.
- `customer.other` and `company.other` must be arrays. Each entry is a string or an object `{title, content}` where both are strings. Other types return 422.
- `webhook.headers` must be an object of strings. It can be left out.
- `company.logo_b64` must be valid base64 (invalid characters are rejected) and a readable image. Larger or unreadable images return 422.
- `company.logo_url` is downloaded up to 2,000,000 bytes; see [Logo](#logo) for every check.
- `decimals: 0` is kept: amounts are rounded to whole units.
- The FTP connection and each FTP command time out after 60 seconds. Downloading a remote logo (`company.logo_url`) is abandoned after 10 seconds in total.

## Notes

`company.logo_url` must be reachable from the server running `invoice-as-a-service`, without redirect (see [Logo](#logo)). Use `company.logo_b64` to send the image inline.

### File names

The PDF is named `invoice_<id>_<unix time>.pdf`, where `<id>` is the invoice `id` reduced to the characters `A-Z a-z 0-9 . _ -`. The same name is used for the FTP file, the `filename` of the webhook and Zapier file part, and the email attachment. The `id` itself is not changed: the PDF and the email subject and body show it as sent.

- Accented letters and other characters with an ASCII equivalent are transliterated (`é` becomes `e`). Every other character, including `/`, `\`, quotes, spaces, control characters and emoji, is replaced by `_` or dropped.
- Runs of `_` or `.` collapse into one. Leading `.`, `_` and `-`, and trailing `.` and `_`, are removed, so `../../etc/passwd` becomes `etc_passwd`.
- A name that is a Windows device name (`CON`, `NUL`, `COM1`...) gets a `_` prefix.
- The `<id>` part is at most 200 characters. An `id` with nothing left after cleaning, such as `...`, becomes `unnamed`.
- An `id` such as `x/a/b/c` is uploaded as `invoice_x_a_b_c_<unix time>.pdf`: an upload no longer creates subdirectories on the FTP server.

`zapier.filename` (and `DELIVERY_ZAPIER_FILENAME`) goes through the same cleaning, (200 characters at most, the extension kept), then is sent as the `filename` of the file part and as the `filename` field. It is used as given otherwise: no extension is added, and an extension the caller wrote (`.pdf`) is kept. The `extension` field stays `pdf`. When nothing is left after cleaning, the default `invoice_<id>_<unix time>.pdf` name is sent.

### PDF metadata

Every generated PDF carries these document properties:

- **Title**: `Invoice <id>` (localized)
- **Author**: `company.summary`
- **Subject**: `Invoice for <customer.summary>` (localized)
- **Creator** and **Producer**: `invoice-as-a-service`
- **CreationDate** and **ModDate**: generation time, in UTC (not the invoice `date`)

### PDF signature

The operator can sign every generated PDF with a server-side key. The signature is never part of the request. It is an invisible CMS signature (`adbe.pkcs7.detached`, added as a PDF incremental update), so PDF readers show the document as signed and warn about any later edit. Without a key, the PDF is not signed.

Set a certificate and its private key, both PEM encoded, with environment variables:

| Variable                    | Description                                                               |
| --------------------------- | ------------------------------------------------------------------------- |
| **PDF_SIGN_CERT**           | X.509 certificate, as plain text (`\n` accepted instead of real newlines) |
| **PDF_SIGN_CERT_FILE_PATH** | Path to the certificate file, used when `PDF_SIGN_CERT` is empty          |
| **PDF_SIGN_KEY**            | Private key, as plain text                                                |
| **PDF_SIGN_KEY_FILE_PATH**  | Path to the private key file, used when `PDF_SIGN_KEY` is empty           |
| **PDF_SIGN_KEY_PASSPHRASE** | Passphrase of the private key (optional)                                  |

Two optional variables make the signature verifiable by third parties:

| Variable                       | Description                                                                     |
| ------------------------------ | ------------------------------------------------------------------------------- |
| **PDF_SIGN_CHAIN**             | Intermediate certificates of your CA, PEM bundle as plain text (`\n` accepted)  |
| **PDF_SIGN_CHAIN_FILE_PATH**   | Path to the intermediate certificates file, used when `PDF_SIGN_CHAIN` is empty |
| **PDF_SIGN_TIMESTAMP_URL**     | HTTP(S) URL of an RFC 3161 timestamp authority. Empty means no timestamp        |
| **PDF_SIGN_TIMESTAMP_TIMEOUT** | Seconds to wait for the timestamp authority, `10` by default                    |

- Signing is on as soon as a certificate and a key are set. Nothing set means no signing.
- Only one of the two set, an unreadable file, a wrong passphrase or a key that does not match the certificate fails the request with a server error. An invoice is never silently sent unsigned.
- A self-signed certificate works, but readers show it as untrusted. Use a certificate from a CA trusted by your readers (for example an Adobe Approved Trust List one) to get a green check.
- **Chain.** Readers validate the signer's certificate up to a trusted root. Most CAs issue through an intermediate certificate that readers do not have: put it in `PDF_SIGN_CHAIN`, otherwise the check stays orange. List the intermediates only, not the root and not the signer's certificate. Text between the PEM blocks is ignored, and a bundle without a valid certificate fails the request.
- **Timestamp.** A timestamp from a trusted authority proves the signature was made while your certificate was valid, so it stays valid after the certificate expires. The service sends the SHA-256 of the signature to the authority (nothing else leaves the server) and embeds the signed reply. Free authorities exist, and most CAs run one for their customers.
- A timestamp authority that is down, slow (see the timeout), refuses the request or answers for another request fails the request with a server error. Signing never falls back to an untimestamped signature.
- A chain or a timestamp URL without a certificate and key fails the request, so a half-set configuration is never ignored.
- Each timestamp and each chain certificate adds a few KB to the PDF.

Generate a self-signed pair for testing:

```sh
openssl req -x509 -newkey rsa:3072 -nodes -days 365 -subj "/CN=My Company" -keyout sign.key -out sign.crt
PDF_SIGN_CERT_FILE_PATH=sign.crt PDF_SIGN_KEY_FILE_PATH=sign.key
```

Check a signed PDF with `pdfsig invoice.pdf` (poppler) or Adobe Reader.

### Logs

Secrets are masked in every log channel; personal data (names, addresses, emails, invoice content) is logged as is.

- URLs keep scheme, host, port and path. Userinfo is dropped, and a query string or fragment becomes `?[redacted]` (presigned S3 URLs). A Zapier hook URL keeps only `https://hooks.zapier.com/hooks/catch/[redacted]`.
- The value of `Authorization`, `X-Api-Key`, `X-Auth-Token` and of `password`, `token`, `secret`, `signature`, `api_key`, `access_key` style fields is replaced by `[redacted]`, as are `Bearer` and `Basic` credentials and private key blocks.
- The secrets set in the environment (FTP, SMTP and signing passwords, `API_TOKEN`, `APP_KEY`, `DELIVERY_WEBHOOK_HEADERS` values...) are masked wherever they appear, when at least 6 characters long.
- Line breaks and other control characters (TAB, NUL, DEL, NEL, U+2028, U+2029) in logged values are written as visible escapes (`\n`, `\t`, `\x00`, `\u2028`...), so a request value cannot forge a log line. Only the stack frames of an exception span several lines.
- A failure of the masking itself replaces the whole log line with a fixed notice.
