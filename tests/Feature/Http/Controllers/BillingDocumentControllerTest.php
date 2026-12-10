<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Models\Branch;
use App\Models\Folio;
use App\Models\FolioItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class BillingDocumentControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_folio_statement_renders_charges_payments_and_balance(): void
    {
        $branch = Branch::factory()->create(['address' => 'Island Road']);
        $folio = Folio::factory()->for($branch)->create(['folio_no' => 'FOL-STATEMENT']);
        FolioItem::factory()->for($folio)->create([
            'description' => '<script>alert(1)</script>',
            'amount' => 10_000,
            'tax_amount' => 1_000,
            'service_amount' => 500,
        ]);
        Payment::factory()->for($folio)->create([
            'amount' => 5_000,
            'reference' => 'PAYMENT-REF-01',
        ]);
        $user = $this->userWithPermissions($branch, ['billing.view']);

        $this->actingAs($user)
            ->get(route('billing.folios.statement', $folio))
            ->assertOk()
            ->assertSeeText('FOL-STATEMENT')
            ->assertSeeText('PHP 65.00')
            ->assertSeeText('PAYMENT-REF-01')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);

        $this->get(route('billing.folios.show', $folio))
            ->assertOk()
            ->assertSee(route('billing.folios.statement', $folio), false);
    }

    public function test_issued_invoice_renders_snapshot_lines_and_print_action(): void
    {
        $branch = Branch::factory()->create([
            'address' => '1 Resort Way, San Juan, Batangas',
            'phone' => '+63 900 000 0000',
            'email' => 'billing@example.test',
            'facebook_url' => 'https://facebook.com/cococavana',
            'instagram_url' => 'https://instagram.com/cococavana',
        ]);
        $folio = Folio::factory()->for($branch)->create(['folio_no' => 'FOL-INVOICE']);
        $folioItem = FolioItem::factory()->for($folio)->create([
            'description' => 'Room accommodation',
            'amount' => 10_000,
            'tax_amount' => 1_000,
            'service_amount' => 500,
        ]);
        $invoice = Invoice::factory()->for($folio)->create([
            'invoice_no' => 'INV-BR-0001',
            'status' => InvoiceStatus::Issued,
            'subtotal' => 10_000,
            'tax_total' => 1_000,
            'service_total' => 500,
            'total' => 11_500,
        ]);
        InvoiceItem::factory()->for($invoice)->create([
            'folio_item_id' => $folioItem->getKey(),
            'description' => 'Room accommodation',
            'amount' => 10_000,
            'tax_amount' => 1_000,
            'service_amount' => 500,
        ]);
        Payment::factory()->for($folio)->create(['amount' => 5_000]);
        $user = $this->userWithPermissions($branch, ['billing.view']);

        $response = $this->actingAs($user)
            ->get(route('billing.invoices.show', $invoice))
            ->assertOk();

        $response
            ->assertSeeText('INV-BR-0001')
            ->assertSeeText('Room accommodation')
            ->assertSeeText('PHP 115.00')
            ->assertSeeText('PHP 65.00')
            ->assertSeeText('Address')
            ->assertSeeText('1 Resort Way, San Juan, Batangas')
            ->assertSeeText('Phone')
            ->assertSeeText('+63 900 000 0000')
            ->assertSeeText('Email')
            ->assertSeeText('billing@example.test')
            ->assertSeeText('Facebook')
            ->assertSeeText('https://facebook.com/cococavana')
            ->assertSeeText('Instagram')
            ->assertSeeText('https://instagram.com/cococavana')
            ->assertDontSee('document-footer-name', false)
            ->assertDontSee('href="https://facebook.com/cococavana"', false);

        $content = $response->getContent();
        $headerEndPosition = strpos($content, '</header>');
        $addressPosition = strpos($content, '1 Resort Way, San Juan, Batangas');
        $phonePosition = strpos($content, '+63 900 000 0000');
        $emailPosition = strpos($content, 'billing@example.test');
        $invoiceTotalPosition = strpos($content, 'Invoice total');
        $facebookUrlPosition = strpos($content, 'https://facebook.com/cococavana');

        $this->assertIsInt($headerEndPosition);
        $this->assertIsInt($addressPosition);
        $this->assertIsInt($phonePosition);
        $this->assertIsInt($emailPosition);
        $this->assertIsInt($invoiceTotalPosition);
        $this->assertIsInt($facebookUrlPosition);
        $this->assertLessThan($headerEndPosition, $addressPosition);
        $this->assertLessThan($headerEndPosition, $phonePosition);
        $this->assertLessThan($headerEndPosition, $emailPosition);
        $this->assertGreaterThan($invoiceTotalPosition, $facebookUrlPosition);

        $this->get(route('billing.folios.show', $folio))
            ->assertOk()
            ->assertSee(route('billing.invoices.show', $invoice), false);
    }

    public function test_completed_payment_renders_a_receipt_with_reference_and_print_action(): void
    {
        $branch = Branch::factory()->create();
        $folio = Folio::factory()->for($branch)->create(['folio_no' => 'FOL-RECEIPT']);
        $paymentMethod = PaymentMethod::factory()->for($branch)->create(['name' => 'Cash']);
        $payment = Payment::factory()->for($folio)->create([
            'payment_method_id' => $paymentMethod->getKey(),
            'amount' => 7_500,
            'reference' => 'CASH-REC-01',
        ]);
        $user = $this->userWithPermissions($branch, ['billing.view']);

        $this->actingAs($user)
            ->get(route('billing.payments.receipt', $payment))
            ->assertOk()
            ->assertSeeText('Payment receipt')
            ->assertSeeText('PHP 75.00')
            ->assertSeeText('Cash')
            ->assertSeeText('CASH-REC-01');

        $this->get(route('billing.folios.show', $folio))
            ->assertOk()
            ->assertSee(route('billing.payments.receipt', $payment), false);
    }

    public function test_draft_invoices_and_incomplete_payments_are_not_printable(): void
    {
        $branch = Branch::factory()->create();
        $folio = Folio::factory()->for($branch)->create();
        $invoice = Invoice::factory()->for($folio)->create(['status' => InvoiceStatus::Draft]);
        $payment = Payment::factory()->for($folio)->create(['status' => PaymentStatus::Pending]);
        $user = $this->userWithPermissions($branch, ['billing.view']);

        $this->actingAs($user)
            ->get(route('billing.invoices.show', $invoice))
            ->assertNotFound();
        $this->get(route('billing.payments.receipt', $payment))
            ->assertNotFound();
    }

    public function test_billing_documents_are_scoped_to_the_current_branch(): void
    {
        $branch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        $otherFolio = Folio::factory()->for($otherBranch)->create();
        $otherInvoice = Invoice::factory()->for($otherFolio)->create();
        $otherPayment = Payment::factory()->for($otherFolio)->create();
        $user = $this->userWithPermissions($branch, ['billing.view']);

        $this->actingAs($user)
            ->get(route('billing.folios.statement', $otherFolio))
            ->assertNotFound();
        $this->get(route('billing.invoices.show', $otherInvoice))
            ->assertNotFound();
        $this->get(route('billing.payments.receipt', $otherPayment))
            ->assertNotFound();
    }

    public function test_billing_documents_require_view_permission(): void
    {
        $branch = Branch::factory()->create();
        $folio = Folio::factory()->for($branch)->create();
        $user = User::factory()->create();
        $user->branches()->attach($branch);
        $user->switchToBranch($branch);

        $this->actingAs($user)
            ->get(route('billing.folios.statement', $folio))
            ->assertForbidden();
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function userWithPermissions(Branch $branch, array $permissions): User
    {
        app(PermissionSeeder::class)->run();

        $user = User::factory()->create();
        $user->branches()->attach($branch);
        $user->switchToBranch($branch);

        setPermissionsTeamId($branch->getKey());
        $user->givePermissionTo(
            Permission::query()
                ->where('guard_name', 'web')
                ->whereIn('name', $permissions)
                ->get(),
        );
        setPermissionsTeamId(null);

        return $user;
    }
}
