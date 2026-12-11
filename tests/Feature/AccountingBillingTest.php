<?php

namespace Tests\Feature;

use App\Enums\PaymentType;
use App\Models\Branch;
use App\Models\Folio;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use App\Services\AccountingOperations;
use App\Services\AccountingSetup;
use App\Services\FolioService;
use App\Services\NightAuditService;
use App\Services\PaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AccountingBillingTest extends TestCase
{
    use RefreshDatabase;

    public function test_deposit_charges_refund_and_void_stay_balanced_and_use_original_payment_account(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC', 'currency' => 'PHP']);
        $cash = $this->financialAccount($branch, '100');
        $bank = $this->financialAccount($branch, '101');
        $method = $branch->paymentMethods()->create(['name' => 'Cash', 'type' => 'cash', 'is_active' => true]);
        DB::table('payment_methods')->where('id', $method->id)->update(['accounting_account_id' => $cash]);
        app(AccountingSetup::class)->activate($branch);
        $branch->taxRules()->create(['name' => 'Tax', 'kind' => 'tax', 'rate_bps' => 1000, 'applies_to' => 'room', 'is_inclusive' => false, 'is_active' => true]);
        $branch->taxRules()->create(['name' => 'Service', 'kind' => 'service', 'rate_bps' => 500, 'applies_to' => 'room', 'is_inclusive' => false, 'is_active' => true]);
        [$reservation, $night] = $this->reservation($branch);
        $folios = app(FolioService::class);
        $folio = $folios->openForReservation($branch, $reservation);
        $payments = app(PaymentService::class);
        $deposit = $payments->record($branch, $folio, $method->id, 5000, PaymentType::Deposit, null, null);
        $this->assertSame(-5000, $this->balance($branch, '2200'));

        $item = $folios->postRoomNightCharge($branch, $folio, $night, 'night_audit');
        $this->assertSame(6500, $this->balance($branch, '1100'));
        $this->assertSame(0, $this->balance($branch, '2200'));
        $this->assertSame(-10000, $this->balance($branch, '4100'));
        $this->assertSame(-1000, $this->balance($branch, '2100'));
        $this->assertSame(-500, $this->balance($branch, '2300'));
        $this->assertSame($item->id, $folios->postRoomNightCharge($branch, $folio, $night, 'night_audit')->id);

        $refund = $payments->record($branch, $folio, $method->id, 1000, PaymentType::Refund, null, null);
        $this->assertSame(7500, $this->balance($branch, '1100'));
        $payments->void($branch, $refund, 'Error', null);
        DB::table('payment_methods')->where('id', $method->id)->update(['accounting_account_id' => $bank]);
        $payments->void($branch, $deposit, 'Error', null);
        $this->assertSame(0, $this->balance($branch, '100'));
        $this->assertSame(0, $this->balance($branch, '101'));
        $this->assertSame(11500, $this->balance($branch, '1100'));
        $folios->reverseItem($branch, $item);
        $this->assertSame(0, $this->balance($branch, '1100'));
        $this->assertSame(0, $this->balance($branch, '4100'));
        $totals = DB::table('journal_lines')->selectRaw('SUM(debit) as debits, SUM(credit) as credits')->first();
        $this->assertSame((int) $totals->debits, (int) $totals->credits);
    }

    public function test_activation_refuses_trial_transactions_and_unmapped_methods(): void
    {
        $branch = Branch::factory()->create();
        $branch->paymentMethods()->create(['name' => 'Unmapped', 'type' => 'cash', 'is_active' => true]);
        try {
            app(AccountingSetup::class)->activate($branch);
            $this->fail('An unmapped payment method was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('activation', $exception->errors());
        }
        $branch->paymentMethods()->update(['is_active' => false]);
        $folio = Folio::factory()->for($branch)->create(['currency' => $branch->currency]);
        $branch->folioItems()->create(['folio_id' => $folio->id, 'type' => 'charge', 'description' => 'Trial',
            'quantity' => 1, 'unit_amount' => 100, 'amount' => 100, 'posted_on' => '2026-12-10']);

        $this->expectException(ValidationException::class);
        app(AccountingSetup::class)->activate($branch);
    }

    public function test_overpayment_and_charge_void_remain_guest_liabilities(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC', 'currency' => 'PHP']);
        $cash = $this->financialAccount($branch, '100');
        $method = $branch->paymentMethods()->create(['name' => 'Cash', 'type' => 'cash', 'is_active' => true]);
        DB::table('payment_methods')->where('id', $method->id)->update(['accounting_account_id' => $cash]);
        app(AccountingSetup::class)->activate($branch);
        [$reservation, $night] = $this->reservation($branch);
        $folios = app(FolioService::class);
        $folio = $folios->openForReservation($branch, $reservation);
        $payments = app(PaymentService::class);
        $payments->record($branch, $folio, $method->id, 15000, PaymentType::Deposit, null, null);
        $item = $folios->postRoomNightCharge($branch, $folio, $night, 'night_audit');
        $this->assertSame(0, $this->balance($branch, '1100'));
        $this->assertSame(-5000, $this->balance($branch, '2200'));

        $payments->record($branch, $folio, $method->id, 3000, PaymentType::Refund, null, null);
        $this->assertSame(-2000, $this->balance($branch, '2200'));
        $folios->voidItem($branch, $item, 'Charge entered in error', null);

        $this->assertSame(0, $this->balance($branch, '1100'));
        $this->assertSame(-12000, $this->balance($branch, '2200'));
        $this->assertSame(12000, $this->balance($branch, '100'));
        $this->assertSame(0, $this->balance($branch, '4100'));
    }

    public function test_backdated_charge_is_rejected_if_later_folio_activity_would_distort_historical_balances(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC', 'currency' => 'PHP']);
        $cash = $this->financialAccount($branch, '100');
        $method = $branch->paymentMethods()->create(['name' => 'Cash', 'type' => 'cash', 'is_active' => true]);
        DB::table('payment_methods')->where('id', $method->id)->update(['accounting_account_id' => $cash]);
        app(AccountingSetup::class)->activate($branch);
        [$reservation, $night] = $this->reservation($branch);
        $folios = app(FolioService::class);
        $folio = $folios->openForReservation($branch, $reservation);
        $this->travelTo('2026-12-11 12:00:00');
        app(PaymentService::class)->record($branch, $folio, $method->id, 5000, PaymentType::Deposit, null, null);

        try {
            $folios->postRoomNightCharge($branch, $folio, $night, 'night_audit');
            $this->fail('A backdated charge after later folio activity was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('date', $exception->errors());
        }

        $this->assertDatabaseCount('folio_items', 0);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertSame(-5000, $this->balance($branch, '2200'));
    }

    public function test_closed_period_rolls_back_billing_payment_and_void(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC', 'currency' => 'PHP']);
        $cash = $this->financialAccount($branch, '100');
        $method = $branch->paymentMethods()->create(['name' => 'Cash', 'type' => 'cash', 'is_active' => true]);
        DB::table('payment_methods')->where('id', $method->id)->update(['accounting_account_id' => $cash]);
        app(AccountingSetup::class)->activate($branch);
        [$reservation, $night] = $this->reservation($branch);
        $folio = app(FolioService::class)->openForReservation($branch, $reservation);
        $service = app(PaymentService::class);
        $payment = $service->record($branch, $folio, $method->id, 5000, PaymentType::Deposit, null, null);
        $actor = User::factory()->create();
        $actor->branches()->attach($branch);
        app(AccountingOperations::class)->closePeriod($branch, $actor, '2026-12-10');
        $night->update(['rate_amount' => 0]);
        foreach ([
            fn () => $service->record($branch, $folio, $method->id, 1000, PaymentType::Payment, null, null),
            fn () => $service->void($branch, $payment, 'Correction', null),
            fn () => app(FolioService::class)->postRoomNightCharge($branch, $folio, $night, 'night_audit'),
        ] as $action) {
            try {
                $action();
                $this->fail('Billing changed in a closed period.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('date', $exception->errors());
            }
        }

        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'completed']);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseCount('folio_items', 0);
    }

    public function test_payment_void_requires_reactivating_the_original_account_after_remapping(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC', 'currency' => 'PHP']);
        $actor = User::factory()->create();
        $actor->branches()->attach($branch);
        $cash = $this->financialAccount($branch, '100');
        $bank = $this->financialAccount($branch, '101');
        $method = $branch->paymentMethods()->create(['name' => 'Cash', 'type' => 'cash', 'is_active' => true]);
        DB::table('payment_methods')->where('id', $method->id)->update(['accounting_account_id' => $cash]);
        app(AccountingSetup::class)->activate($branch);
        [$reservation] = $this->reservation($branch);
        $folio = app(FolioService::class)->openForReservation($branch, $reservation);
        $payments = app(PaymentService::class);
        $payment = $payments->record($branch, $folio, $method->id, 5000, PaymentType::Deposit, null, $actor);
        $operations = app(AccountingOperations::class);
        $operations->mapPaymentMethod($branch, $actor, $method->id, $bank);
        $operations->setAccountActive($branch, $actor, $cash, false);

        try {
            $operations->reconcile($branch, $actor, $cash, '2026-12-10', 5000, null);
            $this->fail('An inactive account cannot be reconciled.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('account', $exception->errors());
        }
        try {
            $payments->void($branch, $payment, 'Correction', $actor);
            $this->fail('A payment cannot be voided while its original account is inactive.');
        } catch (ValidationException $exception) {
            $this->assertSame("Reactivate the payment's original financial account before voiding it.", $exception->errors()['payment'][0]);
        }
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'completed']);
        $operations->setAccountActive($branch, $actor, $cash, true);
        $payments->void($branch, $payment, 'Correction', $actor);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'voided']);
        $this->assertSame(0, $this->balance($branch, '100'));
    }

    public function test_night_audit_records_the_actor_on_automatic_journal_entries(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC', 'currency' => 'PHP']);
        app(AccountingSetup::class)->activate($branch);
        [$reservation] = $this->reservation($branch);
        app(FolioService::class)->openForReservation($branch, $reservation);
        $actor = User::factory()->create();
        $actor->branches()->attach($branch);

        app(NightAuditService::class)->run($branch, CarbonImmutable::parse('2026-12-10', 'UTC'), $actor);

        $this->assertDatabaseHas('journal_entries', ['branch_id' => $branch->id, 'source_type' => 'folio_item', 'created_by' => $actor->id]);
    }

    private function financialAccount(Branch $branch, string $code): int
    {
        return DB::table('accounting_accounts')->insertGetId([
            'branch_id' => $branch->id, 'code' => $code, 'name' => $code,
            'type' => 'asset', 'financial_kind' => 'cash', 'is_active' => true,
        ]);
    }

    private function balance(Branch $branch, string $code): int
    {
        $totals = DB::table('journal_lines as lines')->join('accounting_accounts as accounts', 'accounts.id', '=', 'lines.accounting_account_id')
            ->where('lines.branch_id', $branch->id)->where('accounts.code', $code)->selectRaw('SUM(lines.debit) as debits, SUM(lines.credit) as credits')->first();

        return (int) $totals->debits - (int) $totals->credits;
    }

    private function reservation(Branch $branch): array
    {
        $reservation = Reservation::factory()->for($branch)->create(['status' => 'checked_in', 'check_in' => '2026-12-10', 'check_out' => '2026-12-11']);
        $room = Room::factory()->for($branch)->create();
        $plan = RatePlan::factory()->for($branch)->create();
        $reservationRoom = $branch->reservationRooms()->create([
            'reservation_id' => $reservation->id, 'room_id' => $room->id, 'rate_plan_id' => $plan->id,
            'stay_type' => 'night', 'check_in' => '2026-12-10', 'check_out' => '2026-12-11',
            'adults' => 1, 'children' => 0, 'infants' => 0, 'extra_adults' => 0, 'extra_children' => 0,
            'extra_amount' => 0, 'total_amount' => 10000, 'status' => 'in_house',
        ]);
        $night = $branch->roomNights()->create([
            'room_id' => $room->id, 'reservation_room_id' => $reservationRoom->id,
            'stay_date' => '2026-12-10', 'rate_amount' => 10000, 'status' => 'occupied',
        ]);

        return [$reservation, $night];
    }
}
