<?php

namespace App\Helpers;

use Log;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\View;

class PDF
{
    // Identifies this service as the tool that generated the document, in the PDF info dictionary.
    private const GENERATOR = 'invoice-as-a-service';

    // Seconds Dompdf waits on a remote logo (company.logo_url) before giving up.
    public const REMOTE_FETCH_TIMEOUT_SECONDS = 10;

    // Rendering the maximum 500 items measured about 200 MB, above the default 128M memory_limit.
    public const RENDER_MEMORY_BYTES = 256 * 1024 * 1024;
    public const RENDER_MEMORY_LIMIT = '256M';

    // Upper bound for a render. max_execution_time counts CPU time only (on Linux), not waits on
    // sockets, so it does not bound the deliveries that run after the render.
    public const RENDER_TIME_LIMIT_SECONDS = 180;

    // Local images the template may embed (the paid stamp). Dompdf reads local files only below its
    // chroot (plus its own package directory), so this keeps every other local path unreadable.
    public const LOCAL_ASSET_DIRECTORIES = ['img'];

    public $id;
    public $currency;
    public $lang;
    public $date;
    public $due_date;
    public $paid;
    public $payment_link;
    public $purchase_order;
    public $notes;

    public $items;
    public $customer;
    public $company;

    public $sub_total;
    public $tax_total;
    public $total;

    public $decimals;
    // Example of the number 1234.56, see NumberFormat.
    public $number_format;

    public function __construct($id, $currency, $lang, $date, $due_date, $paid, $payment_link, $purchase_order, $notes, $items, $customer, $company, $sub_total, $tax_total, $total, $decimals = 2, $number_format = null)
    {
        $this->decimals = $decimals;
        $this->number_format = NumberFormat::resolve($number_format);
        $this->id = $id;
        $this->currency = $currency;
        $this->lang = $lang;
        $this->date = $date;
        $this->due_date = $due_date;
        $this->paid = $paid;
        $this->payment_link = $payment_link;
        $this->purchase_order = $purchase_order;
        $this->notes = $notes;
        $this->items = $items;
        $this->customer = $customer;
        $this->company = $company;
        $this->sub_total = $sub_total;
        $this->tax_total = $tax_total;
        $this->total = $total;
    }

    public function build($template = 'default')
    {
        Log::info("💰💰💰  Building invoice #" . $this->id . ': ' . $this->total . ' ' . $this->currency . ' (from ' . $this->company['summary'] . ' to ' . $this->customer['summary'] . ')');
        Log::debug($this->toString());

        $template = strtolower($template);

        self::raiseRenderLimits();

        $options = new Options();
        $options->set('isRemoteEnabled', true);
        $options->setChroot(array_map('public_path', self::LOCAL_ASSET_DIRECTORIES));
        $pdf = new Dompdf($options);

        $context = stream_context_create([
            'ssl' => [
                'verify_peer'      => false,
                'verify_peer_name' => false,
                'allow_self_signed'=> true,
            ],
            'http' => [
                'timeout' => self::REMOTE_FETCH_TIMEOUT_SECONDS,
            ],
        ]);
        $pdf->setHttpContext($context);
        $pdf->loadHtml(View::make('invoices.'.$template, ['data' => $this]));
        $pdf->render();
        $this->addMetadata($pdf);

        // Signing must come last: any later byte change would invalidate the signature.
        $signer = PdfSigner::fromConfig();
        $output = $pdf->output();

        return $signer === null ? $output : $signer->sign($output);
    }

    /**
     * Gives a render enough memory and time: raises memory_limit to RENDER_MEMORY_LIMIT when it is
     * lower (an unlimited -1 stays), and sets the execution time limit.
     */
    public static function raiseRenderLimits(): void
    {
        $memory = self::raisedMemoryLimit(ini_get('memory_limit'));
        if ($memory !== null) {
            ini_set('memory_limit', $memory);
        }

        set_time_limit(self::RENDER_TIME_LIMIT_SECONDS);
    }

    /**
     * @return string|null the memory_limit to set, or null when $current already allows a render
     */
    public static function raisedMemoryLimit(string $current): ?string
    {
        if ($current === '-1' || self::iniBytes($current) >= self::RENDER_MEMORY_BYTES) {
            return null;
        }

        return self::RENDER_MEMORY_LIMIT;
    }

    // Converts a php.ini size such as "128M" to bytes.
    private static function iniBytes(string $value): int
    {
        $value = trim($value);

        return (int) $value * match (strtoupper(substr($value, -1))) {
            'G' => 1024 ** 3,
            'M' => 1024 ** 2,
            'K' => 1024,
            default => 1,
        };
    }

    // Dompdf already sets Title (from the template <title>) and defaults Producer and the dates;
    // override them so the PDF names this service and the dates are UTC at generation time.
    private function addMetadata(Dompdf $pdf): void
    {
        $now = 'D:' . gmdate('YmdHis') . "+00'00'";

        $pdf->addInfo('Author', $this->company['summary']);
        $pdf->addInfo('Subject', __('messages.metadata_subject', ['customer' => $this->customer['summary']]));
        $pdf->addInfo('Creator', self::GENERATOR);
        $pdf->addInfo('Producer', self::GENERATOR);
        $pdf->addInfo('CreationDate', $now);
        $pdf->addInfo('ModDate', $now);
    }

    // Totals: always `decimals` decimals.
    public function amount($value)
    {
        return NumberFormat::format($value, $this->decimals, $this->number_format);
    }

    // Unit prices: at least `decimals` decimals, more when the price needs them.
    public function price($value)
    {
        return NumberFormat::formatAuto($value, $this->decimals, $this->number_format);
    }

    // Quantities and tax rates: only the decimals they need.
    public function number($value)
    {
        return NumberFormat::formatAuto($value, 0, $this->number_format);
    }

    public function toString()
    {
        return json_encode([
          'id' => $this->id,
          'currency' => $this->currency,
          'lang' => $this->lang,
          'date' => $this->date,
          'due_date' => $this->due_date,
          'paid' => $this->paid,
          'payment_link' => $this->payment_link,
          'purchase_order' => $this->purchase_order,
          'notes' => $this->notes,
          'items' => $this->items,
          'customer' => $this->customer,
          'company' => $this->company,
          'sub_total' => $this->sub_total,
          'tax_total' => $this->tax_total,
          'total' => $this->total,
        ], JSON_PRETTY_PRINT);
    }

}
