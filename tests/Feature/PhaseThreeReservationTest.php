<?php

namespace Tests\Feature;

use App\Enums\CompanyType;
use App\Enums\PaymentType;
use App\Enums\ReservationRoomStatus;
use App\Enums\ReservationSource;
use App\Enums\ReservationStatus;
use App\Events\GuestCheckedIn;
use App\Events\GuestCheckedOut;
use App\Events\ReservationConfirmed;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Guest;
use App\Models\Organization;
use App\Models\PromoCode;
use App\Models\Quotation;
use App\Models\Rate;
use App\Models\RatePlan;
use App\Models\RateRestriction;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomBlock;
use App\Models\User;
use App\Services\AccountingSetup;
use App\Services\FolioService;
use App\Services\PaymentService;
use App\Services\ReservationAvailability;
use App\Services\ReservationBookingService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PhaseThreeReservationTest extends TestCase
{
    use RefreshDatabase;

    public function test_night_booking_creates_period_blocks_and_prices_each_night(): void
    {
        Event::fake();
        [$branch, $guest] = $this->branchWithGuest();
        $room = Room::factory()->create([
            'branch_id' => $branch->getKey(),
            'max_adults' => 3,
            'max_children' => 2,
            'max_occupancy' => 4,
            'included_max' => 2,
            'base_rate' => 10_000,
            'extra_adult_fee' => 1_000,
            'extra_child_fee' => 500,
            'stay_types' => 'both',
        ]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $checkIn = now()->addDays(5)->toDateString();
        $checkOut = now()->addDays(7)->toDateString();

        $reservation = app(ReservationBookingService::class)->create(
            $branch,
            $this->reservationData($guest, $checkIn, $checkOut, 'confirmed'),
            [[
                'room_id' => $room->getKey(),
                'rate_plan_id' => $ratePlan->getKey(),
                'stay_type' => 'night',
                'adults' => 3,
                'children' => 1,
            ]],
        );

        $roomBooking = $reservation->rooms->first();

        $this->assertSame(23_000, $reservation->total_amount);
        $this->assertDatabaseCount('room_blocks', 4);
        $this->assertDatabaseCount('room_nights', 2);
        $this->assertTrue(RoomBlock::query()
            ->where('room_id', $room->getKey())
            ->whereDate('block_date', $checkIn)
            ->where('period', 'pm')
            ->exists());
        $this->assertTrue(RoomBlock::query()
            ->where('room_id', $room->getKey())
            ->whereDate('block_date', $checkOut)
            ->where('period', 'am')
            ->exists());
        $this->assertSame(1, $roomBooking->extra_adults);
        $this->assertSame(3_000, $roomBooking->extra_amount);
        Event::assertDispatched(ReservationConfirmed::class);
    }

    public function test_day_booking_occupies_both_periods_on_the_same_date(): void
    {
        [$branch, $guest] = $this->branchWithGuest();
        $room = Room::factory()->create([
            'branch_id' => $branch->getKey(),
            'stay_types' => 'day',
            'base_rate' => 4_500,
        ]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $day = now()->addDays(3)->toDateString();

        $reservation = app(ReservationBookingService::class)->create(
            $branch,
            $this->reservationData($guest, $day, $day),
            [[
                'room_id' => $room->getKey(),
                'rate_plan_id' => $ratePlan->getKey(),
                'stay_type' => 'day',
                'adults' => 1,
            ]],
        );

        $this->assertSame(4_500, $reservation->total_amount);
        $this->assertSame(2, RoomBlock::query()
            ->where('room_id', $room->getKey())
            ->whereDate('block_date', $day)
            ->count());
        $this->assertDatabaseCount('room_nights', 1);
    }

    public function test_seasonal_rate_and_promo_code_are_applied_in_integer_minor_units(): void
    {
        [$branch, $guest] = $this->branchWithGuest();
        $room = Room::factory()->create([
            'branch_id' => $branch->getKey(),
            'base_rate' => 5_000,
        ]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $checkIn = now()->addDays(5)->toDateString();
        $checkOut = now()->addDays(6)->toDateString();
        $dayBit = 1 << (now()->addDays(5)->dayOfWeekIso - 1);

        Rate::factory()->create([
            'branch_id' => $branch->getKey(),
            'room_id' => $room->getKey(),
            'room_type_id' => null,
            'rate_plan_id' => $ratePlan->getKey(),
            'stay_type' => 'night',
            'start_date' => $checkIn,
            'end_date' => $checkOut,
            'days_of_week' => $dayBit,
            'price' => 12_000,
        ]);
        $promoCode = PromoCode::factory()->create([
            'branch_id' => $branch->getKey(),
            'rate_plan_id' => $ratePlan->getKey(),
            'discount_type' => 'percent',
            'discount_value' => 10,
            'valid_from' => $checkIn,
            'valid_to' => $checkOut,
        ]);

        $reservation = app(ReservationBookingService::class)->create(
            $branch,
            $this->reservationData($guest, $checkIn, $checkOut) + ['promo_code_id' => $promoCode->getKey()],
            [[
                'room_id' => $room->getKey(),
                'rate_plan_id' => $ratePlan->getKey(),
                'stay_type' => 'night',
                'adults' => 1,
            ]],
        );

        $this->assertSame(10_800, $reservation->rooms->first()->total_amount);
        $this->assertSame(1_200, $reservation->discount_amount);
        $this->assertSame(10_800, $reservation->total_amount);
        $this->assertSame(1, $promoCode->fresh()->used_count);
        $this->assertDatabaseHas('room_nights', [
            'reservation_room_id' => $reservation->rooms->first()->getKey(),
            'rate_amount' => 10_800,
        ]);
    }

    public function test_nightly_promotion_only_discounts_matching_stay_dates_in_quote_and_booking(): void
    {
        $this->travelTo(now()->startOfDay());
        [$branch, $guest] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.manage']);
        $room = Room::factory()->create(['branch_id' => $branch->id, 'base_rate' => 10_000]);
        $plan = RatePlan::factory()->create(['branch_id' => $branch->id]);
        $arrival = now()->addDays(5)->toDateString();
        $discountDate = now()->addDays(6)->toDateString();
        $departure = now()->addDays(8)->toDateString();
        $promo = PromoCode::factory()->create([
            'rate_plan_id' => $plan->id, 'application_scope' => 'matching_nights',
            'discount_type' => 'percent', 'discount_value' => 10,
            'valid_from' => $discountDate, 'valid_to' => $discountDate,
        ]);
        $selection = [['room_id' => $room->id, 'rate_plan_id' => $plan->id, 'stay_type' => 'night', 'adults' => 1, 'children' => 0, 'infants' => 0]];

        $quote = app(ReservationBookingService::class)->previewQuotation(
            $branch, $selection, CarbonImmutable::parse($arrival), CarbonImmutable::parse($departure), $promo->id, $user,
        );
        $this->assertSame(29_000, $quote['total']);
        $this->assertSame([10_000, 9_000, 10_000], array_column($quote['rooms'][0]['dates'], 'amount'));

        setPermissionsTeamId($branch->id);
        Livewire::actingAs($user)->test('pages::reservations.form')
            ->set('checkIn', $arrival)
            ->set('checkOut', $departure)
            ->set('roomSelections.0.room_id', (string) $room->id)
            ->set('roomSelections.0.rate_plan_id', (string) $plan->id)
            ->set('promoCodeId', (string) $promo->id)
            ->assertSet('depositRequired', '145.00');
        $reservation = app(ReservationBookingService::class)->create(
            $branch, $this->reservationData($guest, $arrival, $departure) + ['promo_code_id' => $promo->id], $selection, $user,
        );
        $this->assertSame(29_000, $reservation->total_amount);
        $this->assertSame(9_000, (int) $branch->roomNights()->where('reservation_room_id', $reservation->rooms->first()->id)
            ->whereDate('stay_date', $discountDate)->value('rate_amount'));
        setPermissionsTeamId(null);
    }

    public function test_nightly_promotion_rejects_nonmatching_dates_and_expired_booking_deadline(): void
    {
        $this->travelTo(now()->startOfDay());
        [$branch, $guest] = $this->branchWithGuest();
        $room = Room::factory()->create(['branch_id' => $branch->id, 'base_rate' => 10_000]);
        $plan = RatePlan::factory()->create(['branch_id' => $branch->id]);
        $promo = PromoCode::factory()->create([
            'rate_plan_id' => $plan->id, 'application_scope' => 'matching_nights',
            'valid_from' => now()->addDays(10)->toDateString(), 'valid_to' => now()->addDays(11)->toDateString(),
        ]);
        $arrival = now()->addDays(5)->toDateString();
        $departure = now()->addDays(7)->toDateString();
        $selection = [['room_id' => $room->id, 'rate_plan_id' => $plan->id, 'stay_type' => 'night', 'adults' => 1]];
        try {
            app(ReservationBookingService::class)->create(
                $branch, $this->reservationData($guest, $arrival, $departure) + ['promo_code_id' => $promo->id], $selection,
            );
            $this->fail('A promotion without a matching stay date should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('promo_code_id', $exception->errors());
        }

        $promo->update(['valid_from' => $arrival, 'valid_to' => $departure, 'book_by' => now()->subDays(2)->toDateString()]);
        try {
            app(ReservationBookingService::class)->create(
                $branch, $this->reservationData($guest, $arrival, $departure) + ['promo_code_id' => $promo->id], $selection,
            );
            $this->fail('An expired booking deadline should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertSame('The booking deadline for this promo code has passed.', $exception->errors()['promo_code_id'][0]);
        }
        $this->assertDatabaseCount('reservations', 0);
    }

    public function test_fixed_nightly_promotion_is_capped_per_room_and_stay_date(): void
    {
        $this->travelTo(now()->startOfDay());
        [$branch, $guest] = $this->branchWithGuest();
        $first = Room::factory()->create(['branch_id' => $branch->id, 'base_rate' => 3_000]);
        $second = Room::factory()->create(['branch_id' => $branch->id, 'base_rate' => 10_000]);
        $plan = RatePlan::factory()->create(['branch_id' => $branch->id]);
        $arrival = now()->addDays(3)->toDateString();
        $departure = now()->addDays(5)->toDateString();
        $promo = PromoCode::factory()->create([
            'rate_plan_id' => $plan->id, 'application_scope' => 'matching_nights',
            'discount_type' => 'fixed', 'discount_value' => 5_000,
            'valid_from' => $arrival, 'valid_to' => now()->addDays(4)->toDateString(),
        ]);
        $selection = [
            ['room_id' => $first->id, 'rate_plan_id' => $plan->id, 'stay_type' => 'night', 'adults' => 1],
            ['room_id' => $second->id, 'rate_plan_id' => $plan->id, 'stay_type' => 'night', 'adults' => 1],
        ];

        $reservation = app(ReservationBookingService::class)->create(
            $branch, $this->reservationData($guest, $arrival, $departure) + ['promo_code_id' => $promo->id], $selection,
        );

        $this->assertSame(16_000, $reservation->discount_amount);
        $this->assertSame(10_000, $reservation->total_amount);
        $this->assertSame([0, 10_000], $reservation->rooms->pluck('total_amount')->all());
    }

    public function test_matching_date_promotion_applies_to_a_day_stay(): void
    {
        $this->travelTo(now()->startOfDay());
        [$branch, $guest] = $this->branchWithGuest();
        $room = Room::factory()->create(['branch_id' => $branch->id, 'base_rate' => 10_000, 'stay_types' => 'day']);
        $plan = RatePlan::factory()->create(['branch_id' => $branch->id]);
        $date = now()->addDays(3)->toDateString();
        $promo = PromoCode::factory()->create([
            'rate_plan_id' => $plan->id, 'application_scope' => 'matching_nights',
            'discount_type' => 'percent', 'discount_value' => 20, 'valid_from' => $date, 'valid_to' => $date,
        ]);

        $reservation = app(ReservationBookingService::class)->create(
            $branch,
            $this->reservationData($guest, $date, $date) + ['promo_code_id' => $promo->id],
            [['room_id' => $room->id, 'rate_plan_id' => $plan->id, 'stay_type' => 'day', 'adults' => 1]],
        );

        $this->assertSame(8_000, $reservation->total_amount);
        $this->assertSame(2_000, $reservation->discount_amount);
    }

    public function test_promotion_form_saves_nightly_scope_and_booking_deadline(): void
    {
        $this->travelTo(now()->startOfDay());
        [$branch] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['rates.manage']);
        $plan = RatePlan::factory()->create(['branch_id' => $branch->id]);
        $deadline = now()->addDays(3)->toDateString();
        setPermissionsTeamId($branch->id);

        Livewire::actingAs($user)->test('pages::rates.promotions.form')
            ->set('promoRatePlanId', (string) $plan->id)
            ->set('promoCode', 'PARTIAL')
            ->set('applicationScope', 'matching_nights')
            ->set('bookBy', $deadline)
            ->call('save')
            ->assertHasNoErrors();

        $promo = $branch->promoCodes()->where('code', 'PARTIAL')->sole();
        $this->assertSame('matching_nights', $promo->application_scope);
        $this->assertSame($deadline, $promo->book_by->toDateString());
        setPermissionsTeamId(null);
    }

    public function test_applicable_minimum_stay_restriction_prevents_booking(): void
    {
        [$branch, $guest] = $this->branchWithGuest();
        $room = Room::factory()->create(['branch_id' => $branch->getKey()]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $checkIn = now()->addDays(5)->toDateString();
        $checkOut = now()->addDays(6)->toDateString();

        RateRestriction::factory()->create([
            'branch_id' => $branch->getKey(),
            'room_id' => $room->getKey(),
            'room_type_id' => null,
            'rate_plan_id' => $ratePlan->getKey(),
            'stay_type' => 'night',
            'start_date' => $checkIn,
            'end_date' => $checkOut,
            'min_stay' => 2,
        ]);

        try {
            app(ReservationBookingService::class)->create(
                $branch,
                $this->reservationData($guest, $checkIn, $checkOut),
                [[
                    'room_id' => $room->getKey(),
                    'rate_plan_id' => $ratePlan->getKey(),
                    'stay_type' => 'night',
                    'adults' => 1,
                ]],
            );
            $this->fail('A stay shorter than the minimum should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('check_out', $exception->errors());
        }

        $this->assertDatabaseCount('reservations', 0);
    }

    public function test_double_booking_is_rejected_without_creating_another_reservation(): void
    {
        [$branch, $guest] = $this->branchWithGuest();
        $room = Room::factory()->create(['branch_id' => $branch->getKey()]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $checkIn = now()->addDays(5)->toDateString();
        $checkOut = now()->addDays(6)->toDateString();
        $service = app(ReservationBookingService::class);
        $selection = [[
            'room_id' => $room->getKey(),
            'rate_plan_id' => $ratePlan->getKey(),
            'stay_type' => 'night',
            'adults' => 1,
        ]];

        $service->create($branch, $this->reservationData($guest, $checkIn, $checkOut), $selection);

        try {
            $service->create($branch, $this->reservationData($guest, $checkIn, $checkOut), $selection);
            $this->fail('The same room and period should not be bookable twice.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('rooms', $exception->errors());
        }

        $this->assertDatabaseCount('reservations', 1);
        $this->assertDatabaseCount('room_blocks', 2);
    }

    public function test_check_in_and_check_out_update_room_stays_and_dispatch_events(): void
    {
        Event::fake();
        [$branch, $guest] = $this->branchWithGuest();
        $room = Room::factory()->create(['branch_id' => $branch->getKey()]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $checkIn = now()->addDays(5)->toDateString();
        $checkOut = now()->addDays(6)->toDateString();
        $service = app(ReservationBookingService::class);
        $selection = [[
            'room_id' => $room->getKey(),
            'rate_plan_id' => $ratePlan->getKey(),
            'stay_type' => 'night',
            'adults' => 1,
        ]];
        $reservation = $service->create(
            $branch,
            $this->reservationData($guest, $checkIn, $checkOut, 'confirmed'),
            $selection,
        );

        $service->checkIn($branch, $reservation);
        $this->assertSame(ReservationRoomStatus::InHouse, $reservation->rooms()->first()->fresh()->status);
        $this->assertDatabaseHas('room_nights', ['status' => 'occupied']);
        Event::assertDispatched(GuestCheckedIn::class);

        $service->checkOut($branch, $reservation);
        $this->assertSame(ReservationStatus::CheckedOut, $reservation->fresh()->status);
        $this->assertDatabaseCount('room_blocks', 0);
        Event::assertDispatched(GuestCheckedOut::class);

        $nextReservation = $service->create(
            $branch,
            $this->reservationData($guest, $checkIn, $checkOut),
            $selection,
        );
        $this->assertNotSame($reservation->getKey(), $nextReservation->getKey());
    }

    public function test_cancellation_releases_blocks_and_room_nights(): void
    {
        [$branch, $guest] = $this->branchWithGuest();
        $room = Room::factory()->create(['branch_id' => $branch->getKey()]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $checkIn = now()->addDays(5)->toDateString();
        $checkOut = now()->addDays(6)->toDateString();
        $reservation = app(ReservationBookingService::class)->create(
            $branch,
            $this->reservationData($guest, $checkIn, $checkOut),
            [[
                'room_id' => $room->getKey(),
                'rate_plan_id' => $ratePlan->getKey(),
                'stay_type' => 'night',
                'adults' => 1,
            ]],
        );

        app(ReservationBookingService::class)->cancel($branch, $reservation);

        $this->assertSame(ReservationStatus::Cancelled, $reservation->fresh()->status);
        $this->assertDatabaseCount('room_blocks', 0);
        $this->assertDatabaseCount('room_nights', 0);
    }

    public function test_guest_from_another_organization_cannot_be_used_for_a_branch_booking(): void
    {
        [$branch] = $this->branchWithGuest();
        $foreignGuest = Guest::factory()->for(Organization::factory())->create();
        $room = Room::factory()->create(['branch_id' => $branch->getKey()]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $checkIn = now()->addDays(5)->toDateString();

        try {
            app(ReservationBookingService::class)->create(
                $branch,
                $this->reservationData($foreignGuest, $checkIn, now()->addDays(6)->toDateString()),
                [[
                    'room_id' => $room->getKey(),
                    'rate_plan_id' => $ratePlan->getKey(),
                    'stay_type' => 'night',
                    'adults' => 1,
                ]],
            );
            $this->fail('A guest from another organization should not be selectable.');
        } catch (ModelNotFoundException) {
            $this->assertDatabaseCount('reservations', 0);
        }
    }

    public function test_room_from_another_branch_cannot_be_booked(): void
    {
        [$branch, $guest] = $this->branchWithGuest();
        $otherBranch = Branch::factory()->create(['organization_id' => $branch->organization_id]);
        $room = Room::factory()->create(['branch_id' => $otherBranch->getKey()]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $otherBranch->getKey()]);
        $checkIn = now()->addDays(5)->toDateString();

        try {
            app(ReservationBookingService::class)->create(
                $branch,
                $this->reservationData($guest, $checkIn, now()->addDays(6)->toDateString()),
                [[
                    'room_id' => $room->getKey(),
                    'rate_plan_id' => $ratePlan->getKey(),
                    'stay_type' => 'night',
                    'adults' => 1,
                ]],
            );
            $this->fail('A room from another branch should not be selectable.');
        } catch (ModelNotFoundException) {
            $this->assertDatabaseCount('reservations', 0);
        }
    }

    public function test_booking_can_add_a_guest_select_the_only_rate_and_record_an_accounted_deposit(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC', 'currency' => 'PHP']);
        $user = $this->userWithPermissions($branch, ['reservations.manage', 'guests.manage', 'billing.view', 'billing.manage']);
        $room = Room::factory()->create(['branch_id' => $branch->id, 'base_rate' => 10_000]);
        $plan = RatePlan::factory()->create(['branch_id' => $branch->id, 'is_active' => true]);
        $cash = DB::table('accounting_accounts')->insertGetId([
            'branch_id' => $branch->id, 'code' => '100', 'name' => 'Cash', 'type' => 'asset',
            'financial_kind' => 'cash', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $method = $branch->paymentMethods()->create(['name' => 'Cash', 'type' => 'cash', 'is_active' => true]);
        DB::table('payment_methods')->where('id', $method->id)->update(['accounting_account_id' => $cash]);
        app(AccountingSetup::class)->activate($branch);
        setPermissionsTeamId($branch->id);

        $form = Livewire::actingAs($user)->test('pages::reservations.form')
            ->assertSee('Add a new guest')
            ->assertSet('roomSelections.0.rate_plan_id', (string) $plan->id)
            ->set('newGuestFirstName', 'Alex')
            ->set('newGuestLastName', 'Guest')
            ->set('newGuestPhone', '123456')
            ->call('addGuest')
            ->assertHasNoErrors();
        $guest = Guest::query()->where('organization_id', $branch->organization_id)->sole();
        $form->assertSet('guestId', (string) $guest->id)
            ->set('roomSelections.0.room_id', (string) $room->id)
            ->assertSee('Estimated room total: PHP 100.00')
            ->assertSet('depositRequired', '50.00')
            ->call('save', true)->assertHasNoErrors();

        $reservation = $branch->reservations()->sole();
        $this->assertSame($guest->id, $reservation->guest_id);
        $this->assertSame('123456', $guest->phone);
        $this->assertSame(10_000, $reservation->total_amount);
        $folio = $branch->folios()->where('reservation_id', $reservation->id)->sole();
        $form->assertRedirect(route('billing.folios.show', $folio));
        $payment = app(PaymentService::class)->record($branch, $folio, $method->id, 5_000, PaymentType::Deposit, null, $user);
        $this->assertDatabaseHas('journal_entries', ['branch_id' => $branch->id, 'source_type' => 'payment', 'source_id' => $payment->id]);
        $this->assertDatabaseHas('journal_lines', ['branch_id' => $branch->id, 'accounting_account_id' => $cash, 'debit' => 5_000]);
        setPermissionsTeamId(null);
    }

    public function test_adding_a_guest_requires_guest_management_permission_and_valid_names(): void
    {
        $branch = Branch::factory()->create();
        $user = $this->userWithPermissions($branch, ['reservations.manage', 'guests.manage']);
        $restricted = $this->userWithPermissions($branch, ['reservations.manage']);
        Room::factory()->create(['branch_id' => $branch->id]);
        RatePlan::factory()->create(['branch_id' => $branch->id]);
        setPermissionsTeamId($branch->id);

        Livewire::actingAs($user)->test('pages::reservations.form')
            ->set('newGuestFirstName', '  ')
            ->call('addGuest')
            ->assertHasErrors(['newGuestFirstName', 'newGuestLastName']);
        Livewire::actingAs($restricted)->test('pages::reservations.form')
            ->set('newGuestFirstName', 'Alex')
            ->set('newGuestLastName', 'Guest')
            ->call('addGuest')->assertForbidden();
        Livewire::actingAs($restricted)->test('pages::reservations.form')
            ->call('save', true)->assertForbidden();
        $this->assertDatabaseCount('guests', 0);
        setPermissionsTeamId(null);
    }

    public function test_booking_requires_a_choice_between_multiple_rates_and_keeps_a_manual_deposit(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        [$branch] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.manage']);
        $room = Room::factory()->create(['branch_id' => $branch->id, 'base_rate' => 10_000]);
        $plan = RatePlan::factory()->create(['branch_id' => $branch->id, 'is_active' => true]);
        RatePlan::factory()->create(['branch_id' => $branch->id, 'is_active' => true]);
        setPermissionsTeamId($branch->id);

        Livewire::actingAs($user)->test('pages::reservations.form')
            ->assertSet('roomSelections.0.rate_plan_id', '')
            ->set('roomSelections.0.room_id', (string) $room->id)
            ->set('roomSelections.0.rate_plan_id', (string) $plan->id)
            ->assertSee('Estimated room total: PHP 100.00')
            ->set('depositRequired', '25.00')
            ->set('checkOut', '2026-12-12')
            ->assertSee('Estimated room total: PHP 200.00')
            ->assertSet('depositRequired', '25.00')
            ->call('addRoom')
            ->assertSet('roomSelections.1.rate_plan_id', '')
            ->assertDontSee('Estimated room total: PHP 200.00');
        setPermissionsTeamId(null);
    }

    public function test_reservation_form_shows_period_conflicts_for_the_selected_dates(): void
    {
        $this->travelTo(now()->startOfDay());
        [$branch] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.manage']);
        $room = Room::factory()->create(['branch_id' => $branch->getKey(), 'stay_types' => 'both', 'base_rate' => 12_345]);
        Room::factory()->create(['branch_id' => $branch->getKey(), 'stay_types' => 'both']);
        RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $arrival = now()->addDays(3)->toDateString();
        $departure = now()->addDays(5)->toDateString();
        $branch->roomBlocks()->create(['room_id' => $room->getKey(), 'block_date' => $arrival, 'period' => 'am']);
        $branch->roomBlocks()->create(['room_id' => $room->getKey(), 'block_date' => $departure, 'period' => 'am']);

        setPermissionsTeamId($branch->getKey());
        Livewire::actingAs($user)
            ->test('pages::reservations.form')
            ->set('checkIn', $arrival)
            ->set('checkOut', $departure)
            ->assertSet('blockedPeriods', [$room->getKey() => [$departure.' AM']])
            ->assertSet('availableStayDates', [$room->getKey() => [$arrival]])
            ->assertSee('Unavailable: '.$departure.' AM')
            ->assertSee('Base rate: PHP 123.45 per stay date; actual rates may differ.')
            ->assertSee('Available nights: '.$arrival)
            ->assertSee('Available for the selected stay')
            ->set('stayType', 'day')
            ->assertSet('blockedPeriods', [$room->getKey() => [$arrival.' AM']])
            ->assertSet('availableStayDates', [$room->getKey() => []])
            ->set('stayType', 'night')
            ->set('checkOut', '')
            ->assertSet('availabilityKnown', false)
            ->assertSee('Choose valid dates within a 366-day range');
        setPermissionsTeamId(null);
    }

    public function test_calendar_selects_a_date_range_and_refreshes_room_availability(): void
    {
        $this->travelTo(now()->startOfDay());
        [$branch] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.manage']);
        $room = Room::factory()->create(['branch_id' => $branch->id]);
        RatePlan::factory()->create(['branch_id' => $branch->id]);
        $arrival = now()->addDays(3)->toDateString();
        $departure = now()->addDays(5)->toDateString();
        $branch->roomBlocks()->create(['room_id' => $room->id, 'block_date' => $departure, 'period' => 'am']);
        setPermissionsTeamId($branch->id);

        Livewire::actingAs($user)->test('pages::reservations.form')
            ->call('selectCalendarDate', $arrival)
            ->assertSet('checkIn', $arrival)
            ->assertSet('calendarAwaitingCheckout', true)
            ->call('selectCalendarDate', $departure)
            ->assertSet('checkOut', $departure)
            ->assertSet('calendarAwaitingCheckout', false)
            ->assertSee('Unavailable: '.$departure.' AM')
            ->call('selectCalendarDate', now()->subDay()->toDateString())
            ->assertHasErrors(['date']);
        setPermissionsTeamId(null);
    }

    public function test_reservation_form_ignores_its_own_blocks_when_editing(): void
    {
        $this->travelTo(now()->startOfDay());
        [$branch, $guest] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.manage']);
        $room = Room::factory()->create(['branch_id' => $branch->getKey()]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $arrival = now()->addDays(3)->toDateString();
        $departure = now()->addDays(4)->toDateString();
        $reservation = app(ReservationBookingService::class)->create(
            $branch,
            $this->reservationData($guest, $arrival, $departure),
            [['room_id' => $room->getKey(), 'rate_plan_id' => $ratePlan->getKey(), 'stay_type' => 'night', 'adults' => 1]],
        );

        setPermissionsTeamId($branch->getKey());
        Livewire::actingAs($user)
            ->test('pages::reservations.form', ['reservation' => $reservation])
            ->assertSet('blockedPeriods', [])
            ->assertSee('Available for the selected stay');
        setPermissionsTeamId(null);
    }

    public function test_reservation_save_rechecks_availability_after_the_preview(): void
    {
        $this->travelTo(now()->startOfDay());
        [$branch, $guest] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.manage']);
        $room = Room::factory()->create(['branch_id' => $branch->getKey()]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);

        setPermissionsTeamId($branch->getKey());
        $form = Livewire::actingAs($user)
            ->test('pages::reservations.form')
            ->set('guestId', (string) $guest->getKey())
            ->set('roomSelections.0.room_id', (string) $room->getKey())
            ->set('roomSelections.0.rate_plan_id', (string) $ratePlan->getKey())
            ->assertSee('Available for the selected stay');

        $branch->roomBlocks()->create(['room_id' => $room->getKey(), 'block_date' => now()->toDateString(), 'period' => 'pm']);

        $form->call('save')->assertHasErrors(['rooms']);
        $this->assertDatabaseCount('reservations', 0);
        setPermissionsTeamId(null);
    }

    public function test_quotation_compares_two_options_without_reserving_and_keeps_a_price_snapshot(): void
    {
        $this->travelTo(now()->startOfDay());
        [$branch] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.view', 'reservations.manage']);
        $roomA = Room::factory()->create(['branch_id' => $branch->getKey(), 'base_rate' => 10_001]);
        $roomB = Room::factory()->create(['branch_id' => $branch->getKey(), 'base_rate' => 15_000]);
        $plan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $promo = PromoCode::factory()->create(['rate_plan_id' => $plan->getKey(), 'discount_type' => 'percent', 'discount_value' => 10]);

        setPermissionsTeamId($branch->getKey());
        $component = Livewire::actingAs($user)
            ->test('pages::reservations.quotations')
            ->set('guestName', 'Taylor Guest')
            ->set('options.A.rooms.0.room_id', (string) $roomA->id)
            ->set('options.A.rooms.0.rate_plan_id', (string) $plan->id)
            ->set('options.A.promo', (string) $promo->id)
            ->call('addRoom', 'B')
            ->set('options.B.rooms.0.room_id', (string) $roomB->id)
            ->set('options.B.rooms.0.rate_plan_id', (string) $plan->id)
            ->call('saveQuotation')
            ->assertHasNoErrors()
            ->assertSee('Taylor Guest')
            ->assertSee('No rooms have been reserved');
        $this->assertSame(1, substr_count($component->html(), 'wire:click="suggestTransfers"'));

        $quotation = Quotation::query()->sole();
        $this->assertSame(9_001, $quotation->options['A']['total']);
        $this->assertSame(4_501, $quotation->options['A']['deposit']);
        $this->assertSame(15_000, $quotation->options['B']['total']);
        $this->assertDatabaseCount('reservations', 0);
        $this->assertDatabaseCount('room_blocks', 0);
        $this->assertSame(0, $promo->fresh()->used_count);
        $roomA->update(['base_rate' => 50_000]);
        $this->actingAs($user)->get(route('reservations.quotations.print', $quotation))
            ->assertOk()->assertSeeText('90.01')->assertDontSeeText('500.00');
        setPermissionsTeamId(null);
    }

    public function test_quotation_rejects_unavailable_rooms_and_other_branch_history(): void
    {
        $this->travelTo(now()->startOfDay());
        [$branch] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.view', 'reservations.manage']);
        $room = Room::factory()->create(['branch_id' => $branch->id]);
        $plan = RatePlan::factory()->create(['branch_id' => $branch->id]);
        $otherQuote = Quotation::factory()->create();
        $branch->roomBlocks()->create(['room_id' => $room->id, 'block_date' => now()->toDateString(), 'period' => 'pm']);

        setPermissionsTeamId($branch->getKey());
        Livewire::actingAs($user)
            ->test('pages::reservations.quotations')
            ->set('guestName', 'Taylor Guest')
            ->set('options.A.rooms.0.room_id', (string) $room->id)
            ->set('options.A.rooms.0.rate_plan_id', (string) $plan->id)
            ->call('saveQuotation')
            ->assertHasErrors(['rooms'])
            ->call('openQuotation', $otherQuote->id)
            ->assertNotFound();

        $this->actingAs($user)->get(route('reservations.quotations.print', $otherQuote))->assertNotFound();
        $this->assertDatabaseCount('quotations', 1);
        setPermissionsTeamId(null);
    }

    public function test_quotation_escapes_guest_names_in_the_preview_and_print_view(): void
    {
        $this->travelTo(now()->startOfDay());
        [$branch] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.manage']);
        $room = Room::factory()->create(['branch_id' => $branch->id]);
        $plan = RatePlan::factory()->create(['branch_id' => $branch->id]);
        $guestName = '<script>alert(1)</script>';
        setPermissionsTeamId($branch->id);

        Livewire::actingAs($user)->test('pages::reservations.quotations')
            ->set('guestName', $guestName)
            ->set('options.A.rooms.0.room_id', (string) $room->id)
            ->set('options.A.rooms.0.rate_plan_id', (string) $plan->id)
            ->call('saveQuotation')
            ->assertHasNoErrors()
            ->assertDontSeeHtml($guestName);

        $this->actingAs($user)->get(route('reservations.quotations.print', Quotation::query()->sole()))
            ->assertOk()->assertDontSee($guestName, false);
        setPermissionsTeamId(null);
    }

    public function test_quotation_suggests_a_room_transfer_for_a_split_stay(): void
    {
        $this->travelTo(now()->startOfDay());
        [$branch] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.manage']);
        $first = Room::factory()->create(['branch_id' => $branch->id, 'number' => '101']);
        $second = Room::factory()->create(['branch_id' => $branch->id, 'number' => '102']);
        $arrival = now()->addDays(3)->toDateString();
        $middle = now()->addDays(4)->toDateString();
        $departure = now()->addDays(5)->toDateString();
        $branch->roomBlocks()->create(['room_id' => $first->id, 'block_date' => $middle, 'period' => 'pm']);
        $branch->roomBlocks()->create(['room_id' => $second->id, 'block_date' => $arrival, 'period' => 'pm']);

        setPermissionsTeamId($branch->id);
        Livewire::actingAs($user)
            ->test('pages::reservations.quotations')
            ->set('checkIn', $arrival)
            ->set('checkOut', $departure)
            ->call('suggestTransfers')
            ->assertHasNoErrors()
            ->assertSet('transferSuggestion', [
                ['room_id' => $first->id, 'room' => $first->number.' - '.$first->name, 'check_in' => $arrival, 'check_out' => $middle],
                ['room_id' => $second->id, 'room' => $second->number.' - '.$second->name, 'check_in' => $middle, 'check_out' => $departure],
            ])
            ->set('checkOut', now()->addDays(6)->toDateString())
            ->assertSet('transferSuggestion', null);
        $this->assertDatabaseCount('reservations', 0);
        setPermissionsTeamId(null);
    }

    public function test_transfer_suggestions_limit_the_number_of_transfers_and_respect_capacity(): void
    {
        $this->travelTo(now()->startOfDay());
        [$branch] = $this->branchWithGuest();
        $arrival = now()->addDays(3);
        $rooms = Room::factory()->count(5)->sequence(
            ['number' => '101'], ['number' => '102'], ['number' => '103'], ['number' => '104'], ['number' => '105'],
        )->create(['branch_id' => $branch->id]);
        foreach ($rooms as $index => $room) {
            for ($night = 0; $night < 5; $night++) {
                if ($night !== $index) {
                    $branch->roomBlocks()->create([
                        'room_id' => $room->id, 'block_date' => $arrival->copy()->addDays($night)->toDateString(), 'period' => 'pm',
                    ]);
                }
            }
        }
        $service = app(ReservationAvailability::class);
        $checkIn = CarbonImmutable::parse($arrival);

        $suggestion = $service->suggestTransfers($branch, $checkIn, $checkIn->addDays(4), 1, 0, 0);

        $this->assertSame($rooms->take(4)->pluck('id')->all(), array_column($suggestion, 'room_id'));
        $this->assertSame([], $service->suggestTransfers($branch, $checkIn, $checkIn->addDays(5), 1, 0, 0));
        $this->assertSame([], $service->suggestTransfers($branch, $checkIn, $checkIn->addDays(4), 3, 0, 0));
    }

    public function test_users_without_reservation_management_cannot_access_quotations(): void
    {
        [$branch] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.view']);
        $quote = Quotation::factory()->for($branch)->create();
        setPermissionsTeamId($branch->id);

        $this->actingAs($user)->get(route('reservations.quotations'))->assertForbidden();
        $this->actingAs($user)->get(route('reservations.quotations.print', $quote))->assertForbidden();
        setPermissionsTeamId(null);
    }

    public function test_quotation_history_can_be_deleted_only_in_the_current_branch(): void
    {
        [$branch] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.manage']);
        $own = Quotation::factory()->for($branch)->create(['guest_name' => 'Taylor Guest']);
        $other = Quotation::factory()->create();

        setPermissionsTeamId($branch->id);
        Livewire::actingAs($user)
            ->test('pages::reservations.quotations')
            ->set('search', 'Taylor')
            ->assertSee('Taylor Guest')
            ->call('deleteQuotation', $own->id)
            ->assertDontSee('Taylor Guest')
            ->call('deleteQuotation', $other->id)
            ->assertNotFound();
        $this->assertModelMissing($own);
        $this->assertModelExists($other);
        setPermissionsTeamId(null);
    }

    public function test_deposit_defaults_to_half_the_discounted_room_total_and_updates_with_stay_changes(): void
    {
        [$branch, $guest] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.manage']);
        $room = Room::factory()->create(['branch_id' => $branch->getKey(), 'base_rate' => 10_001]);
        $secondRoom = Room::factory()->create(['branch_id' => $branch->getKey(), 'base_rate' => 20_000]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $promo = PromoCode::factory()->create(['rate_plan_id' => $ratePlan->getKey(), 'discount_type' => 'fixed', 'discount_value' => 2_001]);
        $checkIn = now()->addDays(5)->toDateString();

        setPermissionsTeamId($branch->getKey());
        Livewire::actingAs($user)
            ->test('pages::reservations.form')
            ->set('guestId', (string) $guest->getKey())
            ->set('checkIn', $checkIn)
            ->set('checkOut', now()->addDays(6)->toDateString())
            ->set('roomSelections.0.room_id', (string) $room->getKey())
            ->set('roomSelections.0.rate_plan_id', (string) $ratePlan->getKey())
            ->assertSet('depositRequired', '50.01')
            ->set('checkOut', now()->addDays(7)->toDateString())
            ->assertSet('depositRequired', '100.01')
            ->call('addRoom')
            ->set('roomSelections.1.room_id', (string) $secondRoom->getKey())
            ->set('roomSelections.1.rate_plan_id', (string) $ratePlan->getKey())
            ->assertSet('depositRequired', '300.01')
            ->set('promoCodeId', (string) $promo->getKey())
            ->assertSet('depositRequired', '290.01')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('reservations'));

        $this->assertDatabaseHas('reservations', [
            'branch_id' => $branch->getKey(),
            'guest_id' => $guest->getKey(),
            'total_amount' => 58_001,
            'deposit_required' => 29_001,
        ]);
        setPermissionsTeamId(null);
    }

    public function test_automatic_deposit_uses_the_room_price_at_save_time(): void
    {
        [$branch, $guest] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.manage']);
        $room = Room::factory()->create(['branch_id' => $branch->getKey(), 'base_rate' => 10_000]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);

        setPermissionsTeamId($branch->getKey());
        $form = Livewire::actingAs($user)
            ->test('pages::reservations.form')
            ->set('guestId', (string) $guest->getKey())
            ->set('roomSelections.0.room_id', (string) $room->getKey())
            ->set('roomSelections.0.rate_plan_id', (string) $ratePlan->getKey())
            ->assertSet('depositRequired', '50.00');
        $room->update(['base_rate' => 12_001]);

        $form->call('save')->assertHasNoErrors();

        $this->assertDatabaseHas('reservations', [
            'branch_id' => $branch->getKey(),
            'total_amount' => 12_001,
            'deposit_required' => 6_001,
        ]);
        setPermissionsTeamId(null);
    }

    public function test_existing_reservation_deposit_is_preserved_when_stay_changes(): void
    {
        [$branch, $guest] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.manage']);
        $room = Room::factory()->create(['branch_id' => $branch->getKey(), 'base_rate' => 10_000]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $reservation = app(ReservationBookingService::class)->create(
            $branch,
            $this->reservationData($guest, now()->addDays(5)->toDateString(), now()->addDays(6)->toDateString()) + ['deposit_required' => 2_000],
            [['room_id' => $room->getKey(), 'rate_plan_id' => $ratePlan->getKey(), 'stay_type' => 'night', 'adults' => 1]],
        );

        setPermissionsTeamId($branch->getKey());
        Livewire::actingAs($user)
            ->test('pages::reservations.form', ['reservation' => $reservation])
            ->assertSet('depositRequired', '20.00')
            ->set('checkOut', now()->addDays(7)->toDateString())
            ->assertSet('depositRequired', '20.00');
        setPermissionsTeamId(null);
    }

    public function test_automatic_deposit_uses_room_rates_and_guest_charges_and_updates_when_room_removed(): void
    {
        [$branch] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.manage']);
        $room = Room::factory()->create([
            'branch_id' => $branch->getKey(),
            'included_max' => 1,
            'base_rate' => 10_000,
            'extra_adult_fee' => 1_000,
        ]);
        $secondRoom = Room::factory()->create(['branch_id' => $branch->getKey(), 'base_rate' => 5_000]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        Rate::factory()->create([
            'room_id' => $room->getKey(),
            'rate_plan_id' => $ratePlan->getKey(),
            'price' => 12_001,
        ]);

        setPermissionsTeamId($branch->getKey());
        Livewire::actingAs($user)
            ->test('pages::reservations.form')
            ->set('roomSelections.0.room_id', (string) $room->getKey())
            ->set('roomSelections.0.rate_plan_id', (string) $ratePlan->getKey())
            ->assertSet('depositRequired', '60.01')
            ->set('roomSelections.0.adults', 2)
            ->assertSet('depositRequired', '65.01')
            ->call('addRoom')
            ->set('roomSelections.1.room_id', (string) $secondRoom->getKey())
            ->set('roomSelections.1.rate_plan_id', (string) $ratePlan->getKey())
            ->assertSet('depositRequired', '90.01')
            ->call('removeRoom', 1)
            ->assertSet('depositRequired', '65.01')
            ->set('depositRequired', '12.34')
            ->set('roomSelections.0.adults', 1)
            ->assertSet('depositRequired', '12.34');
        setPermissionsTeamId(null);
    }

    public function test_automatic_deposit_recalculates_for_a_day_stay_and_reports_an_invalid_promotion(): void
    {
        [$branch] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.manage']);
        $room = Room::factory()->create(['branch_id' => $branch->getKey(), 'base_rate' => 10_000, 'stay_types' => 'both']);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $otherRatePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $promo = PromoCode::factory()->create(['rate_plan_id' => $otherRatePlan->getKey()]);

        setPermissionsTeamId($branch->getKey());
        Livewire::actingAs($user)
            ->test('pages::reservations.form')
            ->set('roomSelections.0.room_id', (string) $room->getKey())
            ->set('roomSelections.0.rate_plan_id', (string) $ratePlan->getKey())
            ->set('checkOut', now()->addDays(2)->toDateString())
            ->assertSet('depositRequired', '100.00')
            ->set('stayType', 'day')
            ->assertSet('depositRequired', '50.00')
            ->set('promoCodeId', (string) $promo->getKey())
            ->assertHasErrors(['rooms'])
            ->assertSet('depositRequired', '')
            ->set('promoCodeId', '')
            ->assertHasNoErrors(['rooms'])
            ->assertSet('depositRequired', '50.00');
        setPermissionsTeamId(null);
    }

    public function test_booking_source_options_only_include_social_channels_configured_for_the_active_branch(): void
    {
        [$branch] = $this->branchWithGuest();
        $branch->update([
            'facebook_url' => 'https://facebook.com/resort',
            'whatsapp_url' => 'https://wa.me/123456789',
        ]);
        Branch::factory()->create(['instagram_url' => 'https://instagram.com/other']);
        $user = $this->userWithPermissions($branch, ['reservations.manage']);
        Room::factory()->create(['branch_id' => $branch->getKey()]);
        RatePlan::factory()->create(['branch_id' => $branch->getKey()]);

        setPermissionsTeamId($branch->getKey());
        Livewire::actingAs($user)
            ->test('pages::reservations.form')
            ->assertSeeHtml('<option value="facebook">Facebook</option>')
            ->assertSeeHtml('<option value="whatsapp">WhatsApp</option>')
            ->assertDontSeeHtml('<option value="instagram">')
            ->assertDontSeeHtml('<option value="tiktok">')
            ->assertDontSeeHtml('<option value="messenger">')
            ->assertDontSeeHtml('<option value="viber">');

        $branch->update([
            'instagram_url' => 'https://instagram.com/resort',
            'tiktok_url' => 'https://tiktok.com/@resort',
            'messenger_url' => 'https://m.me/resort',
            'viber_url' => 'https://invite.viber.com/resort',
        ]);
        Livewire::actingAs($user)
            ->test('pages::reservations.form')
            ->assertSeeHtml('<option value="instagram">Instagram</option>')
            ->assertSeeHtml('<option value="tiktok">TikTok</option>')
            ->assertSeeHtml('<option value="messenger">Messenger</option>')
            ->assertSeeHtml('<option value="viber">Viber</option>');
        setPermissionsTeamId(null);
    }

    public function test_social_booking_source_must_be_configured_but_is_preserved_if_link_is_removed(): void
    {
        [$branch, $guest] = $this->branchWithGuest();
        $branch->update(['facebook_url' => 'https://facebook.com/resort']);
        $user = $this->userWithPermissions($branch, ['reservations.manage']);
        $room = Room::factory()->create(['branch_id' => $branch->getKey(), 'base_rate' => 10_000]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);

        setPermissionsTeamId($branch->getKey());
        $form = Livewire::actingAs($user)
            ->test('pages::reservations.form')
            ->set('guestId', (string) $guest->getKey())
            ->set('roomSelections.0.room_id', (string) $room->getKey())
            ->set('roomSelections.0.rate_plan_id', (string) $ratePlan->getKey())
            ->set('source', 'instagram')
            ->call('save')
            ->assertHasErrors(['source']);
        $this->assertDatabaseCount('reservations', 0);

        $form->set('source', 'facebook')->call('save')->assertHasNoErrors();
        $reservation = Reservation::query()->where('branch_id', $branch->getKey())->sole();
        $this->assertSame(ReservationSource::Facebook, $reservation->source);
        $branch->update(['facebook_url' => null]);

        Livewire::actingAs($user)
            ->test('pages::reservations.form', ['reservation' => $reservation])
            ->assertSeeHtml('<option value="facebook">Facebook</option>')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(ReservationSource::Facebook, $reservation->fresh()->source);
        setPermissionsTeamId(null);
    }

    public function test_reservation_manager_can_create_a_booking_from_the_front_desk_form(): void
    {
        [$branch, $guest] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.view', 'reservations.manage']);
        $room = Room::factory()->create([
            'branch_id' => $branch->getKey(),
            'base_rate' => 20_000,
        ]);
        $secondRoom = Room::factory()->create([
            'branch_id' => $branch->getKey(),
            'base_rate' => 20_000,
        ]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $secondRatePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $checkIn = now()->addDays(5)->toDateString();
        $checkOut = now()->addDays(6)->toDateString();

        setPermissionsTeamId($branch->getKey());
        $form = Livewire::actingAs($user)
            ->test('pages::reservations.form')
            ->assertOk();

        $form
            ->set('guestId', (string) $guest->getKey())
            ->set('source', 'walk_in')
            ->set('stayType', 'night')
            ->set('roomSelections.0.room_id', (string) $room->getKey())
            ->set('roomSelections.0.rate_plan_id', (string) $ratePlan->getKey())
            ->set('checkIn', $checkIn)
            ->set('checkOut', $checkOut)
            ->set('depositRequired', '50.50')
            ->call('addRoom')
            ->set('roomSelections.1.room_id', (string) $secondRoom->getKey())
            ->set('roomSelections.1.rate_plan_id', (string) $secondRatePlan->getKey())
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('reservations'));

        $this->assertDatabaseHas('reservations', [
            'branch_id' => $branch->getKey(),
            'guest_id' => $guest->getKey(),
            'status' => 'pending',
            'deposit_required' => 5_050,
        ]);
        $this->assertDatabaseCount('reservation_rooms', 2);
        $this->assertDatabaseCount('room_blocks', 4);
        $this->assertDatabaseCount('room_nights', 2);
        setPermissionsTeamId(null);
    }

    public function test_reservation_can_be_edited_to_add_rooms_without_losing_received_deposits(): void
    {
        [$branch, $guest] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.manage']);
        $firstRoom = Room::factory()->create([
            'branch_id' => $branch->getKey(),
            'base_rate' => 5_000,
        ]);
        $secondRoom = Room::factory()->create([
            'branch_id' => $branch->getKey(),
            'base_rate' => 8_000,
        ]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $checkIn = now()->addDays(5)->toDateString();
        $checkOut = now()->addDays(6)->toDateString();
        $bookingService = app(ReservationBookingService::class);
        $reservation = $bookingService->create(
            $branch,
            $this->reservationData($guest, $checkIn, $checkOut) + ['deposit_required' => 2_000],
            [[
                'room_id' => $firstRoom->getKey(),
                'rate_plan_id' => $ratePlan->getKey(),
                'stay_type' => 'night',
                'adults' => 1,
            ]],
        );
        $folio = app(FolioService::class)->openForReservation($branch, $reservation);
        $paymentMethod = $branch->paymentMethods()->create([
            'name' => 'Cash desk',
            'type' => 'cash',
            'is_active' => true,
        ]);
        $payment = app(PaymentService::class)->record(
            $branch,
            $folio,
            $paymentMethod->getKey(),
            2_000,
            PaymentType::Deposit,
            null,
            $user,
        );
        $bookingService->confirm($branch, $reservation);

        $updatedReservation = $bookingService->update(
            $branch,
            $reservation,
            $this->reservationData($guest, $checkIn, $checkOut) + ['deposit_required' => 3_000],
            [
                [
                    'room_id' => $firstRoom->getKey(),
                    'rate_plan_id' => $ratePlan->getKey(),
                    'stay_type' => 'night',
                    'adults' => 1,
                ],
                [
                    'room_id' => $secondRoom->getKey(),
                    'rate_plan_id' => $ratePlan->getKey(),
                    'stay_type' => 'night',
                    'adults' => 1,
                ],
            ],
            $user,
        );

        $this->assertSame(13_000, $updatedReservation->total_amount);
        $this->assertSame(3_000, $updatedReservation->deposit_required);
        $this->assertSame(2, $updatedReservation->rooms->count());
        $this->assertDatabaseCount('room_blocks', 4);
        $this->assertDatabaseCount('room_nights', 2);
        $this->assertDatabaseHas('payments', [
            'id' => $payment->getKey(),
            'folio_id' => $folio->getKey(),
            'type' => 'deposit',
            'amount' => 2_000,
            'status' => 'completed',
        ]);
    }

    public function test_reservation_with_posted_folio_items_cannot_be_edited(): void
    {
        [$branch, $guest] = $this->branchWithGuest();
        $room = Room::factory()->create(['branch_id' => $branch->getKey()]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $checkIn = now()->addDays(5)->toDateString();
        $checkOut = now()->addDays(6)->toDateString();
        $bookingService = app(ReservationBookingService::class);
        $reservation = $bookingService->create(
            $branch,
            $this->reservationData($guest, $checkIn, $checkOut, 'confirmed'),
            [[
                'room_id' => $room->getKey(),
                'rate_plan_id' => $ratePlan->getKey(),
                'stay_type' => 'night',
                'adults' => 1,
            ]],
        );
        $folio = app(FolioService::class)->openForReservation($branch, $reservation);
        $branch->folioItems()->create([
            'folio_id' => $folio->getKey(),
            'type' => 'charge',
            'description' => 'Room charge',
            'quantity' => 1,
            'unit_amount' => 10_000,
            'amount' => 10_000,
            'tax_amount' => 0,
            'service_amount' => 0,
            'posted_on' => $checkIn,
        ]);

        try {
            $bookingService->update(
                $branch,
                $reservation,
                $this->reservationData($guest, $checkIn, $checkOut),
                [[
                    'room_id' => $room->getKey(),
                    'rate_plan_id' => $ratePlan->getKey(),
                    'stay_type' => 'night',
                    'adults' => 1,
                ]],
            );
            $this->fail('A reservation with posted folio items must retain its billing history.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reservation', $exception->errors());
        }

        $this->assertDatabaseCount('reservation_rooms', 1);
        $this->assertDatabaseCount('room_blocks', 2);
        $this->assertDatabaseCount('folio_items', 1);
    }

    public function test_down_payment_is_required_before_reservation_confirmation(): void
    {
        [$branch, $guest] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, [
            'reservations.view',
            'reservations.manage',
            'billing.view',
            'billing.manage',
        ]);
        $room = Room::factory()->create([
            'branch_id' => $branch->getKey(),
            'base_rate' => 20_000,
        ]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $checkIn = now()->addDays(5)->toDateString();
        $checkOut = now()->addDays(6)->toDateString();
        $reservation = app(ReservationBookingService::class)->create(
            $branch,
            $this->reservationData($guest, $checkIn, $checkOut) + ['deposit_required' => 5_000],
            [[
                'room_id' => $room->getKey(),
                'rate_plan_id' => $ratePlan->getKey(),
                'stay_type' => 'night',
                'adults' => 1,
            ]],
            $user,
        );
        $folio = $branch->folios()->where('reservation_id', $reservation->getKey())->firstOrFail();
        $paymentMethod = $branch->paymentMethods()->create([
            'name' => 'Cash desk',
            'type' => 'cash',
            'is_active' => true,
        ]);
        $paymentService = app(PaymentService::class);

        setPermissionsTeamId($branch->getKey());
        Livewire::actingAs($user)
            ->test('pages::reservations.index')
            ->assertSeeText('Balance due PHP 200.00')
            ->assertSeeText('Remaining PHP 50.00')
            ->call('updateReservationStatus', $reservation->getKey(), 'confirm')
            ->assertHasErrors('action')
            ->assertSeeText('PHP 50.00 more is due.');
        $this->assertSame(ReservationStatus::Pending, $reservation->fresh()->status);

        $paymentService->record($branch, $folio, $paymentMethod->getKey(), 3_000, PaymentType::Deposit, null, $user);

        Livewire::actingAs($user)
            ->test('pages::reservations.index')
            ->assertSeeText('Balance due PHP 170.00')
            ->assertSeeText('Remaining PHP 20.00')
            ->call('updateReservationStatus', $reservation->getKey(), 'confirm')
            ->assertHasErrors('action');

        $paymentService->record($branch, $folio, $paymentMethod->getKey(), 1_000, PaymentType::Refund, null, $user);

        Livewire::actingAs($user)
            ->test('pages::reservations.index')
            ->assertSeeText('Balance due PHP 180.00')
            ->assertSeeText('Remaining PHP 30.00')
            ->call('updateReservationStatus', $reservation->getKey(), 'confirm')
            ->assertHasErrors('action')
            ->assertSeeText('PHP 30.00 more is due.');

        $paymentService->record($branch, $folio, $paymentMethod->getKey(), 3_000, PaymentType::Payment, null, $user);

        Livewire::actingAs($user)
            ->test('pages::reservations.index')
            ->assertSeeText('Balance due PHP 150.00')
            ->assertSeeText('Remaining PHP 0.00')
            ->call('updateReservationStatus', $reservation->getKey(), 'confirm')
            ->assertHasNoErrors();

        $this->assertSame(ReservationStatus::Confirmed, $reservation->fresh()->status);
        $this->assertDatabaseCount('payments', 3);
        setPermissionsTeamId(null);
    }

    public function test_required_down_payment_cannot_exceed_the_reservation_total(): void
    {
        [$branch, $guest] = $this->branchWithGuest();
        $room = Room::factory()->create([
            'branch_id' => $branch->getKey(),
            'base_rate' => 5_000,
        ]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $checkIn = now()->addDays(5)->toDateString();

        try {
            app(ReservationBookingService::class)->create(
                $branch,
                $this->reservationData($guest, $checkIn, now()->addDays(6)->toDateString()) + ['deposit_required' => 5_001],
                [[
                    'room_id' => $room->getKey(),
                    'rate_plan_id' => $ratePlan->getKey(),
                    'stay_type' => 'night',
                    'adults' => 1,
                ]],
            );
            $this->fail('A required down payment must not exceed the quoted reservation total.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('deposit_required', $exception->errors());
        }

        $this->assertDatabaseCount('reservations', 0);
    }

    public function test_booking_actions_menu_keeps_confirmation_disabled_until_deposit_is_paid(): void
    {
        $branch = Branch::factory()->create();
        $user = $this->userWithPermissions($branch, ['reservations.view', 'reservations.manage']);
        $reservation = Reservation::factory()->for($branch)->create([
            'status' => ReservationStatus::Pending,
            'deposit_required' => 5_000,
            'total_amount' => 10_000,
        ]);

        setPermissionsTeamId($branch->getKey());
        $component = Livewire::actingAs($user)
            ->test('pages::reservations.index')
            ->assertSee('Actions for reservation '.$reservation->code)
            ->assertSee(route('reservations.edit', $reservation), false)
            ->assertSee('Down payment required before confirmation')
            ->assertSee('No-show')
            ->assertDontSee('Print confirmation');

        $this->assertMatchesRegularExpression('/wire:click="updateReservationStatus\('.$reservation->id.", 'confirm'\)\"\\s+disabled/s", $component->html());
        setPermissionsTeamId(null);
    }

    public function test_booking_actions_menu_respects_view_only_permissions_and_hides_empty_menus(): void
    {
        $branch = Branch::factory()->create();
        $user = $this->userWithPermissions($branch, ['reservations.view']);
        $confirmed = Reservation::factory()->for($branch)->create(['status' => ReservationStatus::Confirmed]);
        $cancelled = Reservation::factory()->for($branch)->create(['status' => ReservationStatus::Cancelled]);

        setPermissionsTeamId($branch->getKey());
        Livewire::actingAs($user)
            ->test('pages::reservations.index')
            ->assertSee('Actions for reservation '.$confirmed->code)
            ->assertSee(route('reservations.confirmation', $confirmed), false)
            ->assertSee(route('reservations.registration', $confirmed), false)
            ->assertDontSee('Actions for reservation '.$cancelled->code)
            ->assertDontSee(route('reservations.edit', $confirmed), false)
            ->assertDontSee('Check in')
            ->assertDontSee('Prepare payment');
        setPermissionsTeamId(null);
    }

    public function test_pending_reservation_without_a_folio_can_prepare_payment_from_the_index(): void
    {
        $branch = Branch::factory()->create();
        $user = $this->userWithPermissions($branch, [
            'reservations.view',
            'billing.view',
            'billing.manage',
        ]);
        $reservation = Reservation::factory()
            ->for($branch)
            ->create(['status' => ReservationStatus::Pending]);

        setPermissionsTeamId($branch->getKey());
        Livewire::actingAs($user)
            ->test('pages::reservations.index')
            ->assertSeeText('Prepare payment')
            ->call('prepareReservationPayment', $reservation->getKey())
            ->assertHasNoErrors()
            ->assertSeeText('Payments / folio');

        $this->assertDatabaseHas('folios', [
            'branch_id' => $branch->getKey(),
            'reservation_id' => $reservation->getKey(),
        ]);
        setPermissionsTeamId(null);
    }

    public function test_front_desk_routes_render_for_users_with_branch_permissions(): void
    {
        [$branch, $guest] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, [
            'reservations.view',
            'reservations.manage',
            'billing.view',
            'guests.view',
            'guests.manage',
            'companies.view',
            'companies.manage',
        ]);
        $this->actingAs($user);
        Company::factory()->create(['organization_id' => $branch->organization_id]);
        $room = Room::factory()->create(['branch_id' => $branch->getKey()]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $checkIn = now()->addDays(5)->toDateString();
        $reservation = app(ReservationBookingService::class)->create(
            $branch,
            $this->reservationData($guest, $checkIn, now()->addDays(6)->toDateString()),
            [[
                'room_id' => $room->getKey(),
                'rate_plan_id' => $ratePlan->getKey(),
                'stay_type' => 'night',
                'adults' => 1,
            ]],
        );
        app(ReservationBookingService::class)->confirm($branch, $reservation);
        $folio = app(FolioService::class)->openForReservation($branch, $reservation);

        $this->get(route('reservations'))
            ->assertOk()
            ->assertSeeText('Reservations')
            ->assertSeeText('Payments / folio')
            ->assertSee(route('billing.folios.show', $folio->getKey()), false);
        $this->get(route('reservations.availability'))->assertOk()->assertSeeText('Room availability');
        $this->get(route('reservations.create'))->assertOk()->assertSeeText('New reservation');
        $this->get(route('reservations.edit', $reservation))->assertOk()->assertSeeText('Edit reservation');

        $otherBranch = Branch::factory()->create(['organization_id' => $branch->organization_id]);
        $otherRoom = Room::factory()->create(['branch_id' => $otherBranch->getKey()]);
        $otherRatePlan = RatePlan::factory()->create(['branch_id' => $otherBranch->getKey()]);
        $otherReservation = app(ReservationBookingService::class)->create(
            $otherBranch,
            $this->reservationData($guest, $checkIn, now()->addDays(6)->toDateString()),
            [[
                'room_id' => $otherRoom->getKey(),
                'rate_plan_id' => $otherRatePlan->getKey(),
                'stay_type' => 'night',
                'adults' => 1,
            ]],
        );

        $this->get(route('reservations.edit', $otherReservation))->assertNotFound();
        $this->get(route('guests'))->assertOk()->assertSeeText('Guests');
        $this->get(route('guests.create'))->assertOk()->assertSeeText('Add guest');
        $this->get(route('companies'))->assertOk()->assertSeeText('Companies');
        $this->get(route('companies.create'))->assertOk()->assertSeeText('Add company');
    }

    public function test_availability_periods_are_color_coded_with_text_labels(): void
    {
        [$branch, $guest] = $this->branchWithGuest();
        $user = $this->userWithPermissions($branch, ['reservations.view']);
        $reservedRoom = Room::factory()->create(['branch_id' => $branch->getKey()]);
        $blockedRoom = Room::factory()->create(['branch_id' => $branch->getKey()]);
        Room::factory()->create(['branch_id' => $branch->getKey(), 'status' => 'out_of_order']);
        Room::factory()->create(['branch_id' => $branch->getKey(), 'is_active' => false]);
        $ratePlan = RatePlan::factory()->create(['branch_id' => $branch->getKey()]);
        $reservation = app(ReservationBookingService::class)->create(
            $branch,
            $this->reservationData($guest, now()->toDateString(), now()->addDay()->toDateString()),
            [['room_id' => $reservedRoom->getKey(), 'rate_plan_id' => $ratePlan->getKey(), 'stay_type' => 'night', 'adults' => 1]],
        );
        $branch->roomBlocks()->create(['room_id' => $blockedRoom->getKey(), 'block_date' => now()->toDateString(), 'period' => 'am']);

        setPermissionsTeamId($branch->getKey());
        $component = Livewire::actingAs($user)
            ->test('pages::reservations.availability')
            ->assertSee('Availability color legend')
            ->assertSee($reservation->code)
            ->assertSee('Out of order')
            ->assertSee('Inactive');
        $html = $component->html();

        foreach ([
            'available' => 'text-brand',
            'reserved' => 'text-blue-500',
            'blocked' => 'text-danger',
            'out_of_order' => 'text-day',
            'inactive' => 'text-muted',
        ] as $status => $color) {
            $this->assertMatchesRegularExpression('/<span\s+class="[^"]*'.preg_quote($color, '/').'[^"]*"[^>]*data-status="'.$status.'"/', $html);
        }
        $this->assertDoesNotMatchRegularExpression('/<(?:div|article)\b[^>]*data-status=/', $html);
        setPermissionsTeamId(null);
    }

    public function test_availability_manager_can_toggle_manual_room_blocks(): void
    {
        $branch = Branch::factory()->create();
        $user = $this->userWithPermissions($branch, ['reservations.view', 'reservations.manage']);
        $room = Room::factory()->create(['branch_id' => $branch->getKey()]);
        $today = now()->toDateString();
        setPermissionsTeamId($branch->getKey());

        Livewire::actingAs($user)
            ->test('pages::reservations.availability')
            ->set('date', $today)
            ->call('toggleManualBlock', $room->getKey(), 'am')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('room_blocks', [
            'branch_id' => $branch->getKey(),
            'room_id' => $room->getKey(),
            'period' => 'am',
            'reservation_room_id' => null,
        ]);

        Livewire::actingAs($user)
            ->test('pages::reservations.availability')
            ->set('date', $today)
            ->call('toggleManualBlock', $room->getKey(), 'am')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('room_blocks', 0);
        setPermissionsTeamId(null);
    }

    public function test_phase_three_migration_grants_new_permissions_to_existing_administrators(): void
    {
        $branch = Branch::factory()->create();
        app(PermissionSeeder::class)->run();
        $administrator = Role::create([
            'name' => 'Administrator',
            'guard_name' => 'web',
            'branch_id' => $branch->getKey(),
        ]);
        $migration = require base_path('database/migrations/2026_12_10_105505_grant_reservation_permissions_to_administrators.php');
        $migration->up();

        setPermissionsTeamId($branch->getKey());
        $this->assertTrue($administrator->fresh()->hasPermissionTo('reservations.view'));
        $this->assertTrue($administrator->fresh()->hasPermissionTo('guests.manage'));
        setPermissionsTeamId(null);
    }

    public function test_guest_and_company_forms_save_records_to_the_active_organization(): void
    {
        $branch = Branch::factory()->create();
        $user = $this->userWithPermissions($branch, ['guests.manage', 'companies.manage']);
        setPermissionsTeamId($branch->getKey());

        Livewire::actingAs($user)
            ->test('pages::guests.form')
            ->set('firstName', 'Taylor')
            ->set('lastName', 'Guest')
            ->set('email', 'taylor@example.test')
            ->set('phone', '5550100')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('guests'));

        Livewire::actingAs($user)
            ->test('pages::companies.form')
            ->set('name', 'Island Travel')
            ->set('type', CompanyType::Agent->value)
            ->set('creditLimit', '500.50')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('companies'));

        $this->assertDatabaseHas('guests', [
            'organization_id' => $branch->organization_id,
            'email' => 'taylor@example.test',
        ]);
        $this->assertDatabaseHas('companies', [
            'organization_id' => $branch->organization_id,
            'name' => 'Island Travel',
            'type' => 'agent',
            'credit_limit' => 50_050,
        ]);

        setPermissionsTeamId(null);
    }

    /**
     * @return array{Branch, Guest}
     */
    private function branchWithGuest(): array
    {
        $branch = Branch::factory()->create();
        $guest = Guest::factory()->create([
            'organization_id' => $branch->organization_id,
        ]);

        return [$branch, $guest];
    }

    /**
     * @return array{
     *     guest_id: int,
     *     source: string,
     *     status: string,
     *     check_in: string,
     *     check_out: string
     * }
     */
    private function reservationData(
        Guest $guest,
        string $checkIn,
        string $checkOut,
        string $status = 'pending',
    ): array {
        return [
            'guest_id' => $guest->getKey(),
            'source' => 'walk_in',
            'status' => $status,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
        ];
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
