<?php

namespace Tests\Feature;

use App\Enums\FolioStatus;
use App\Enums\FolioType;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Enums\ReservationRoomStatus;
use App\Enums\ReservationStatus;
use App\Enums\ReservationStayType;
use App\Enums\RoomNightStatus;
use App\Events\GuestCheckedIn;
use App\Events\GuestCheckedOut;
use App\Events\ReservationConfirmed;
use App\Listeners\IssueInvoiceOnGuestCheckedOut;
use App\Listeners\OpenFolioOnReservationConfirmed;
use App\Listeners\PrepareFolioOnGuestCheckedIn;
use App\Models\Branch;
use App\Models\Folio;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\User;
use App\Services\FolioService;
use App\Services\NightAuditService;
use App\Services\PaymentService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PhaseFourBillingTest extends TestCase
{
    use RefreshDatabase;

    public function test_day_stay_checkout_posts_taxed_charges_and_snapshots_an_invoice(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        [$reservation] = $this->reservationWithOccupiedRoom($branch, ReservationStayType::Day, 12_000);
        $branch->taxRules()->create([
            'name' => 'Inclusive tax',
            'kind' => 'tax',
            'rate_bps' => 1_000,
            'applies_to' => 'room',
            'is_inclusive' => true,
            'is_active' => true,
        ]);
        $branch->taxRules()->create([
            'name' => 'Inclusive service',
            'kind' => 'service',
            'rate_bps' => 1_000,
            'applies_to' => 'room',
            'is_inclusive' => true,
            'is_active' => true,
        ]);

        app(OpenFolioOnReservationConfirmed::class)->handle(new ReservationConfirmed($reservation));
        app(PrepareFolioOnGuestCheckedIn::class)->handle(new GuestCheckedIn($reservation));
        $folio = $branch->folios()->where('reservation_id', $reservation->getKey())->firstOrFail();
        $folioItem = $folio->items()->firstOrFail();

        $reservation->forceFill(['status' => ReservationStatus::CheckedOut])->save();
        app(IssueInvoiceOnGuestCheckedOut::class)->handle(new GuestCheckedOut($reservation));
        $invoice = $branch->invoices()->where('folio_id', $folio->getKey())->firstOrFail();
        $invoiceItem = $invoice->items()->firstOrFail();

        $this->assertSame(10_000, $folioItem->amount);
        $this->assertSame(1_000, $folioItem->tax_amount);
        $this->assertSame(1_000, $folioItem->service_amount);
        $this->assertSame(FolioStatus::Closed, $folio->fresh()->status);
        $this->assertSame(12_000, $invoice->total);
        $this->assertSame(1_000, $invoiceItem->service_amount);
    }

    public function test_night_audit_posts_eligible_room_nights_once_and_skips_day_stays(): void
    {
        $this->travelTo('2026-12-10 23:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        [$nightReservation] = $this->reservationWithOccupiedRoom($branch, ReservationStayType::Night, 8_500);
        [$dayReservation] = $this->reservationWithOccupiedRoom($branch, ReservationStayType::Day, 4_500);
        $folioService = app(FolioService::class);
        $nightFolio = $folioService->openForReservation($branch, $nightReservation);
        $dayFolio = $folioService->openForReservation($branch, $dayReservation);
        $businessDate = CarbonImmutable::parse('2026-12-10', 'UTC');

        $firstAudit = app(NightAuditService::class)->run($branch, $businessDate, null);
        $secondAudit = app(NightAuditService::class)->run($branch, $businessDate, null);

        $this->assertSame($firstAudit->getKey(), $secondAudit->getKey());
        $this->assertDatabaseCount('night_audits', 1);
        $this->assertDatabaseHas('folio_items', [
            'branch_id' => $branch->getKey(),
            'folio_id' => $nightFolio->getKey(),
            'source_module' => 'night_audit',
            'source_type' => 'room_night',
            'amount' => 8_500,
        ]);
        $this->assertDatabaseMissing('folio_items', [
            'branch_id' => $branch->getKey(),
            'folio_id' => $dayFolio->getKey(),
        ]);
    }

    public function test_checkout_includes_unposted_night_charges_before_issuing_an_invoice(): void
    {
        $this->travelTo('2026-12-10 23:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        [$reservation] = $this->reservationWithOccupiedRoom($branch, ReservationStayType::Night, 8_500);

        app(OpenFolioOnReservationConfirmed::class)->handle(new ReservationConfirmed($reservation));
        $reservation->forceFill(['status' => ReservationStatus::CheckedOut])->save();
        app(IssueInvoiceOnGuestCheckedOut::class)->handle(new GuestCheckedOut($reservation));

        $folio = $branch->folios()->where('reservation_id', $reservation->getKey())->firstOrFail();
        $invoice = $branch->invoices()->where('folio_id', $folio->getKey())->firstOrFail();

        $this->assertSame(1, $folio->items()->count());
        $this->assertSame('night_audit', $folio->items()->firstOrFail()->source_module);
        $this->assertSame(8_500, $invoice->total);
    }

    public function test_refunds_cannot_exceed_received_payments_or_be_left_unfunded_by_a_void(): void
    {
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $folio = Folio::factory()->for($branch)->create(['type' => FolioType::Guest]);
        $paymentMethod = $branch->paymentMethods()->create([
            'name' => 'Cash desk',
            'type' => 'cash',
            'is_active' => true,
        ]);
        $folioItem = $branch->folioItems()->create([
            'folio_id' => $folio->getKey(),
            'type' => 'charge',
            'description' => 'Room charge',
            'quantity' => 1,
            'unit_amount' => 10_000,
            'amount' => 10_000,
            'tax_amount' => 0,
            'service_amount' => 0,
            'posted_on' => '2026-12-10',
        ]);
        $user = User::factory()->create();
        $user->branches()->attach($branch);
        $service = app(PaymentService::class);
        $payment = $service->record($branch, $folio, $paymentMethod->getKey(), 10_000, PaymentType::Payment, null, $user);

        try {
            $service->record($branch, $folio, $paymentMethod->getKey(), 10_001, PaymentType::Refund, null, $user);
            $this->fail('A refund larger than the received payment must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount', $exception->errors());
        }

        $refund = $service->record($branch, $folio, $paymentMethod->getKey(), 2_000, PaymentType::Refund, null, $user);

        try {
            $service->void($branch, $payment, 'Original payment was incorrectly entered.', $user);
            $this->fail('A payment supporting a completed refund must not be voided.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment', $exception->errors());
        }

        $service->void($branch, $refund, 'Refund was entered in error.', $user);
        $this->assertSame(0, app(FolioService::class)->balance($folio->fresh()));
        $this->assertSame(PaymentStatus::Completed, $payment->fresh()->status);
        $this->assertSame(PaymentStatus::Voided, $refund->fresh()->status);
        $this->assertSame('Refund was entered in error.', $refund->fresh()->void_reason);
        $this->assertModelExists($folioItem);
    }

    public function test_pending_reservation_folio_displays_booking_balance_separately_from_ledger_balance(): void
    {
        $branch = Branch::factory()->create(['currency' => 'PHP']);
        $reservation = Reservation::factory()
            ->for($branch)
            ->create([
                'status' => ReservationStatus::Pending,
                'total_amount' => 20_000,
                'deposit_required' => 5_000,
            ]);
        $user = $this->userWithPermissions($branch, ['billing.view', 'billing.manage']);
        $folio = app(FolioService::class)->openForReservation($branch, $reservation);
        $paymentMethod = $branch->paymentMethods()->create([
            'name' => 'Cash desk',
            'type' => 'cash',
            'is_active' => true,
        ]);
        setPermissionsTeamId($branch->getKey());
        Livewire::actingAs($user)
            ->test('pages::billing.folios.show', ['folio' => $folio->getKey()])
            ->set('paymentMethodId', (string) $paymentMethod->getKey())
            ->set('amount', '30.00')
            ->set('paymentType', PaymentType::Deposit->value)
            ->call('recordPayment')
            ->assertHasNoErrors()
            ->assertSeeText('Amount (PHP)')
            ->assertSeeText('Enter positive amounts in PHP.')
            ->assertSeeText('Reservation balance due')
            ->assertSeeText('PHP 170.00')
            ->assertSeeText('Down payment before confirmation: PHP 50.00')
            ->assertSeeText('Folio ledger balance')
            ->assertSeeText('PHP -30.00');
        setPermissionsTeamId(null);

        $this->assertDatabaseHas('payments', [
            'folio_id' => $folio->getKey(),
            'amount' => 3_000,
            'type' => 'deposit',
        ]);
    }

    public function test_billing_routes_are_permission_protected_and_folios_are_branch_scoped(): void
    {
        $branch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        $currentFolio = Folio::factory()->for($branch)->create(['folio_no' => 'FOL-CURRENT']);
        $otherFolio = Folio::factory()->for($otherBranch)->create(['folio_no' => 'FOL-OTHER']);
        $user = $this->userWithPermissions($branch, ['billing.view']);

        $this->actingAs($user)
            ->get(route('billing'))
            ->assertOk()
            ->assertSeeText($currentFolio->folio_no)
            ->assertDontSeeText($otherFolio->folio_no);
        $this->actingAs($user)
            ->get(route('billing.folios.show', $currentFolio->getKey()))
            ->assertOk()
            ->assertSeeText($currentFolio->folio_no);
        $this->actingAs($user)
            ->get(route('billing.folios.show', $otherFolio->getKey()))
            ->assertNotFound();

        $unauthorizedUser = User::factory()->create();
        $unauthorizedUser->branches()->attach($branch);
        $unauthorizedUser->switchToBranch($branch);

        $this->actingAs($unauthorizedUser)
            ->get(route('billing'))
            ->assertForbidden();
    }

    public function test_payment_method_and_night_audit_pages_render_for_branch_managers(): void
    {
        $branch = Branch::factory()->create();
        $user = $this->userWithPermissions($branch, [
            'billing.manage',
            'night-audits.view',
            'night-audits.manage',
        ]);

        $this->actingAs($user)
            ->get(route('billing.payment-methods'))
            ->assertOk()
            ->assertSeeText('Payment methods');
        $this->actingAs($user)
            ->get(route('billing.payment-methods.create'))
            ->assertOk()
            ->assertSeeText('Add payment method');
        $this->actingAs($user)
            ->get(route('night-audits'))
            ->assertOk()
            ->assertSeeText('Run an audit');
    }

    public function test_billing_permissions_are_granted_to_existing_branch_administrators(): void
    {
        $branch = Branch::factory()->create();
        $administrator = Role::create([
            'name' => 'Administrator',
            'guard_name' => 'web',
            'branch_id' => $branch->getKey(),
        ]);
        $migration = require base_path('database/migrations/2026_12_10_115633_grant_billing_permissions_to_administrators.php');

        $migration->up();

        setPermissionsTeamId($branch->getKey());
        $this->assertTrue($administrator->fresh()->hasPermissionTo('billing.view'));
        $this->assertTrue($administrator->fresh()->hasPermissionTo('night-audits.manage'));
        setPermissionsTeamId(null);
    }

    /**
     * @return array{Reservation, RoomNight}
     */
    private function reservationWithOccupiedRoom(
        Branch $branch,
        ReservationStayType $stayType,
        int $rateAmount,
    ): array {
        $stayDate = '2026-12-10';
        $reservation = Reservation::factory()
            ->for($branch)
            ->create([
                'status' => ReservationStatus::CheckedIn,
                'check_in' => $stayDate,
                'check_out' => $stayType === ReservationStayType::Day ? $stayDate : '2026-12-11',
                'total_amount' => $rateAmount,
            ]);
        $room = Room::factory()->for($branch)->create();
        $ratePlan = RatePlan::factory()->for($branch)->create();
        $reservationRoom = $branch->reservationRooms()->create([
            'reservation_id' => $reservation->getKey(),
            'room_id' => $room->getKey(),
            'rate_plan_id' => $ratePlan->getKey(),
            'stay_type' => $stayType,
            'check_in' => $stayDate,
            'check_out' => $stayType === ReservationStayType::Day ? $stayDate : '2026-12-11',
            'adults' => 1,
            'children' => 0,
            'infants' => 0,
            'extra_adults' => 0,
            'extra_children' => 0,
            'extra_amount' => 0,
            'total_amount' => $rateAmount,
            'status' => ReservationRoomStatus::InHouse,
        ]);
        $roomNight = $branch->roomNights()->create([
            'room_id' => $room->getKey(),
            'stay_date' => $stayDate,
            'reservation_room_id' => $reservationRoom->getKey(),
            'rate_amount' => $rateAmount,
            'status' => RoomNightStatus::Occupied,
        ]);

        return [$reservation, $roomNight];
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
