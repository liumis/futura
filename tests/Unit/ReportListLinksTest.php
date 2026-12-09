<?php

namespace Tests\Unit;

use App\Filament\Admin\Pages\Invoices;
use App\Filament\Admin\Resources\Contacts\ContactResource;
use App\Filament\Admin\Support\ReportListLinks;
use App\Models\Invoice;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReportListLinksTest extends TestCase
{
    #[Test]
    public function invoice_url_opens_invoices_with_edit_invoice(): void
    {
        $invoice = new Invoice;
        $invoice->id = 42;

        $url = ReportListLinks::invoiceUrl($invoice);

        $this->assertStringContainsString(
            Invoices::getUrl(['edit_invoice' => 42]),
            $url,
        );
        $this->assertSame($url, ReportListLinks::invoiceUrl(42));
    }

    #[Test]
    public function contact_url_opens_contact_edit_or_null(): void
    {
        $this->assertNull(ReportListLinks::contactUrl(null));
        $this->assertNull(ReportListLinks::contactUrl(0));

        $this->assertSame(
            ContactResource::getUrl('edit', ['record' => 7]),
            ReportListLinks::contactUrl(7),
        );
    }
}
