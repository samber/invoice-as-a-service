<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The request's "paid" value reaches the PDF layer as a real boolean, and only truthy booleans
 * (true, 1, "1") draw the stamp. Values the validator rejects never reach the PDF.
 */
class PaidFlagTest extends TestCase
{
    // Sentinel: the "paid" key is left out of the request body.
    private const MISSING = '__missing__';

    private function payload(array $override = []): array
    {
        return array_replace_recursive([
            'id' => 'INV-1',
            'currency' => 'EUR',
            'lang' => 'en',
            'date' => 1700000000,
            'due_date' => 1702592000,
            'items' => [
                ['title' => 'Consulting', 'price' => 100, 'quantity' => 2, 'tax' => 20],
            ],
            'customer' => ['summary' => 'Customer Inc', 'address_line_1' => '1 Customer street'],
            'company' => ['summary' => 'Company Inc', 'address_line_1' => '1 Company street'],
        ], $override);
    }

    // Image XObjects in the PDF; the stamp is the only image when no logo is sent.
    private function imageCount(string $pdf): int
    {
        return preg_match_all('#/Subtype\s*/Image\b#', $pdf);
    }

    /**
     * Posts the invoice and returns [response, value of PDF::$paid seen by the template or null
     * when the template never rendered].
     */
    private function submit(mixed $paid, array $override = []): array
    {
        $seen = [];
        View::composer('invoices.default', function ($view) use (&$seen) {
            $seen[] = $view->getData()['data']->paid;
        });

        $body = $this->payload($override);
        if ($paid !== self::MISSING) {
            $body['paid'] = $paid;
        }

        $response = $this->postJson('/api/invoice/generate', $body);

        return [$response, $seen[0] ?? null, count($seen)];
    }

    public static function acceptedValues(): array
    {
        return [
            'missing' => [self::MISSING, false],
            'null' => [null, false],
            'true' => [true, true],
            'false' => [false, false],
            'int 1' => [1, true],
            'int 0' => [0, false],
            'string "1"' => ['1', true],
            'string "0"' => ['0', false],
            'empty string' => ['', false],
        ];
    }

    #[DataProvider('acceptedValues')]
    public function testAcceptedValueDrawsTheStampOnlyWhenTruthy(mixed $paid, bool $expected): void
    {
        [$response, $seen] = $this->submit($paid);

        $response->assertStatus(201);
        $this->assertSame($expected, $seen, 'the PDF layer must receive a real boolean');
        $this->assertSame($expected, $this->imageCount($response->getContent()) > 0, 'stamp presence');
    }

    public static function rejectedValues(): array
    {
        return [
            'string "true"' => ['true'],
            'string "false"' => ['false'],
            'timestamp' => [1702592000],
            'string date' => ['2023-12-15'],
            'empty array' => [[]],
            'array' => [[true]],
        ];
    }

    #[DataProvider('rejectedValues')]
    public function testRejectedValueNeverReachesThePdf(mixed $paid): void
    {
        [$response, $seen, $renders] = $this->submit($paid);

        $response->assertStatus(422);
        $response->assertJsonPath("paid.0", "The paid field must be true or false.");
        $this->assertSame(0, $renders);
        $this->assertNull($seen);
    }

    public function testPaidInvoiceWithZeroDueDateStillDrawsTheStamp(): void
    {
        [$response, $seen] = $this->submit(true, ['due_date' => 0]);

        $response->assertStatus(201);
        $this->assertTrue($seen);
        $this->assertGreaterThan(0, $this->imageCount($response->getContent()));
    }

    public function testDueDateIsNotAffectedByThePaidFlag(): void
    {
        $dueDate = date('d M Y', 1702592000);

        foreach ([true, false] as $paid) {
            $seen = null;
            View::composer('invoices.default', function ($view) use (&$seen) {
                $seen = $view->getData()['data']->due_date;
            });
            $this->postJson('/api/invoice/generate', $this->payload(['paid' => $paid]))->assertStatus(201);
            $this->assertSame($dueDate, $seen);
        }
    }
}
