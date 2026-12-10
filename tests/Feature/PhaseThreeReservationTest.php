<?php

namespace Tests\Feature;

use App\Enums\CompanyType;
use App\Enums\PaymentType;
use App\Enums\ReservationRoomStatus;
use App\Enums\ReservationStatus;
use App\Events\GuestCheckedIn;
use App\Events\GuestCheckedOut;
use App\Events\ReservationConfirmed;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Guest;
use App\Models\Organization;
use App\Models\PromoCode;
use App\Models\Rate;
use App\Models\RatePlan;
use App\Models\RateRestriction;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomBlock;
use App\Models\User;
use App\Services\FolioService;
use App\Services\PaymentService;
use App\Services\ReservationBookingService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
