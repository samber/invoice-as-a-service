# Invoice as a service

[![tests](https://github.com/samber/invoice-as-a-service/actions/workflows/tests.yaml/badge.svg)](https://github.com/samber/invoice-as-a-service/actions/workflows/tests.yaml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

Create **professional PDF invoices** from a simple web request. Use **your own template**, **sign every PDF** with your own certificate, and **send it to remote storage** (S3, FTP, Zapier, email, webhook).

Run it **on your own server**, or use the **hosted version**.

![Example invoice](example.png)

[Example PDF](example.pdf)

## Quick start

Send the smallest valid payload to the hosted endpoint:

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
    "items": [
      {
        "title": "Growth plan",
        "price": 42,
        "tax": 20
      }
    ],
    "customer": {
      "summary": "John Doe",
      "address_line_1": "1 Main Street"
    },
    "company": {
      "summary": "Acme",
      "address_line_1": "2 High Street"
    }
  }'
```

The response is **the PDF** (`201`, `application/pdf`). Open `invoice.pdf`.

Every other property (items, taxes, logo, extra fields, destinations) is in the [full API reference](docs/API.md).

The hosted endpoint is run **best effort, without an SLA**. It receives your invoice data and any FTP or webhook credentials you put in the payload. **Self-host when that matters.**

## Self-host

Requirements: **PHP 8.5**, **Composer**, and these PHP extensions: `dom`, `fileinfo`, `ftp`, `gd`, `libxml`, `mbstring`, `openssl`.

`composer install` fails when one is missing, except `gd`, which dompdf needs to draw logos.

```sh
composer install
php artisan serve
```

Then run the same request against `http://localhost:8000/api/invoice/generate`.

Optional features read their settings from environment variables. Copy `.env.dist` to `.env` and set the `MAIL_*` variables to enable email. See [PDF signature](docs/API.md#pdf-signature) for signing.

### Behind a load balancer or reverse proxy

The API caps each client at 600 requests per minute, counted per client IP. Behind a load balancer (Clever Cloud, nginx, a Kubernetes ingress...) every request comes from the balancer's address, so all clients share one counter and one busy client can get `429` responses for everyone.

Set `TRUSTED_PROXIES` to the addresses of your load balancers, so the app reads the client IP from `X-Forwarded-For`:

```sh
# Comma-separated IPs and CIDR ranges
TRUSTED_PROXIES=10.0.0.0/8,192.168.1.1
```

- Unset or empty (the default): no proxy is trusted and the IP is the one of the TCP peer.
- `X-Forwarded-For`, `-Host`, `-Port` and `-Proto` are only read when the request comes from a listed address.
- A malformed entry is ignored, so it trusts nothing. The valid entries still apply.
- `*` trusts every proxy, and every hop of `X-Forwarded-For`. A client can then pick its own IP and avoid the limit, unless your load balancer replaces the header a client sends. Prefer listing addresses.
- Operators on Clever Cloud must set it to the addresses of their load balancers, from the Clever Cloud documentation. They are not hardcoded here.

## Where the PDF goes

The PDF is **always returned in the HTTP response**. Add an object to the payload to also send it to:

- **AWS S3**, or any S3-compatible storage, through a presigned URL (`s3`)
- an **FTP server** (`ftp`)
- a **webhook** (`webhook`)
- an **email**, with the PDF attached, through your SMTP server (`email`)
- **Zapier**, through a "Catch hook" trigger, to reach Drive, Dropbox and others (`zapier`)

## What it is not

It renders one invoice per request from the data you send. It **stores no invoices**, keeps no customers or invoice numbers, and computes no payments. Use an accounting tool for those.

## Reference

- [API reference](docs/API.md): every property, destination option, instance-wide delivery settings, PDF metadata and PDF signature.

## Contribute

Issues and pull requests are welcome. Where to start:

- template: `resources/views/invoices/default.blade.php`
- controller and input validation: `app/Http/Controllers/InvoiceController.php`
- PDF build: `app/Helpers/PDF.php`
- file storage: `app/Helpers/Storage.php`
- instance-wide delivery settings: `config/delivery.php` and `app/Helpers/Delivery.php`

Run the tests with `vendor/bin/phpunit`.

Generate a presigned S3 upload URL for testing:

```sh
aws configure
node ./scripts/presign-upload-url.js <region> <my-bucket> invoices/201807250018--foobar@example.com.pdf
```

## Show your support

Give a ⭐️ if this project helped you!

[![GitHub Sponsors](https://img.shields.io/github/sponsors/samber?style=for-the-badge)](https://github.com/sponsors/samber)

## License

[MIT](LICENSE)
