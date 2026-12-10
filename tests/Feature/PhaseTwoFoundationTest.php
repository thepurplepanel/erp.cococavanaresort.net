<?php

namespace Tests\Feature;

use App\Models\Amenity;
use App\Models\Branch;
use App\Models\CancellationPolicy;
use App\Models\PromoCode;
use App\Models\Rate;
use App\Models\RatePlan;
use App\Models\RateRestriction;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TaxRule;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PhaseTwoFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_room_route_requires_the_branch_room_view_permission(): void
    {
        $branch = Branch::factory()->create();
        $user = User::factory()->create();
        $user->branches()->attach($branch);
        $user->switchToBranch($branch);

        $this->actingAs($user)
            ->get(route('rooms'))
            ->assertForbidden();
        $this->actingAs($user)
            ->get(route('rooms.categories'))
            ->assertForbidden();
        $this->actingAs($user)
            ->get(route('rooms.amenities'))
            ->assertForbidden();
    }

    public function test_room_viewer_cannot_call_room_management_actions(): void
    {
        $branch = Branch::factory()->create();
        $user = $this->userWithPermissions($branch, ['rooms.view']);

        $this->actingAs($user)
            ->get(route('rooms.categories.create'))
            ->assertForbidden();

        $this->assertDatabaseMissing('room_types', [
            'branch_id' => $branch->id,
            'code' => 'NOPE',
        ]);
    }

    public function test_room_manager_can_create_a_room_with_branch_amenities(): void
    {
        $branch = Branch::factory()->create();
        $user = $this->userWithPermissions($branch, ['rooms.view', 'rooms.manage']);

        setPermissionsTeamId($branch->id);

        try {
            Livewire::actingAs($user)
                ->test('pages::rooms.categories.form')
                ->set('roomTypeName', 'Ocean Villas')
                ->set('roomTypeCode', 'VILLA')
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rooms.categories'));

            Livewire::actingAs($user)
                ->test('pages::rooms.amenities.form')
                ->set('amenityName', 'Wi-Fi')
                ->set('amenityIcon', 'wifi')
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rooms.amenities'));

            $roomType = RoomType::query()->where('branch_id', $branch->id)->firstOrFail();
            $amenity = Amenity::query()->where('branch_id', $branch->id)->firstOrFail();

            Livewire::actingAs($user)
                ->test('pages::rooms.form')
                ->set('roomTypeId', (string) $roomType->id)
                ->set('roomName', 'Ocean Villa')
                ->set('roomNumber', 'V-101')
                ->set('maxAdults', 2)
                ->set('maxChildren', 1)
                ->set('maxOccupancy', 3)
                ->set('baseRate', '150.25')
                ->set('includedMax', 2)
                ->set('extraAdultFee', '10.50')
                ->set('extraChildFee', '5.75')
                ->set('amenityIds', [$amenity->id])
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rooms'));

            $roomId = Room::query()->where('branch_id', $branch->id)->where('number', 'V-101')->value('id');

            Livewire::actingAs($user)
                ->test('pages::rooms.index')
                ->call('setRoomStatus', $roomId, 'blocked')
                ->assertHasNoErrors();
        } finally {
            setPermissionsTeamId(null);
        }

        $this->actingAs($user)
            ->get(route('rooms'))
            ->assertOk()
            ->assertSeeText('Room inventory')
            ->assertSeeText('Base rate: PHP 150.25')
            ->assertSee(route('rooms.categories'))
            ->assertSee(route('rooms.amenities'));
        $this->actingAs($user)
            ->get(route('rooms.categories'))
            ->assertOk()
            ->assertSeeText('Ocean Villas');
        $this->actingAs($user)
            ->get(route('rooms.amenities'))
            ->assertOk()
            ->assertSeeText('Wi-Fi');

        $room = Room::query()->where('branch_id', $branch->id)->where('number', 'V-101')->firstOrFail();
        $this->assertSame('blocked', $room->status);
        $this->assertSame(15_025, $room->base_rate);
        $this->assertSame(1_050, $room->extra_adult_fee);
        $this->assertSame(575, $room->extra_child_fee);

        $this->assertDatabaseHas('amenity_room', [
            'branch_id' => $branch->id,
            'room_id' => $room->id,
            'amenity_id' => $amenity->id,
        ]);
        $this->assertDatabaseHas('activity_log', [
            'branch_id' => $branch->id,
            'subject_type' => Room::class,
            'subject_id' => $room->id,
            'event' => 'created',
        ]);
    }

    public function test_room_manager_can_edit_branch_catalog_records(): void
    {
        $branch = Branch::factory()->create();
        $roomType = RoomType::factory()->for($branch)->create([
            'name' => 'Garden Villa',
            'code' => 'GARDEN',
        ]);
        $amenity = Amenity::factory()->for($branch)->create([
            'name' => 'Garden view',
        ]);
        $room = Room::factory()->for($branch)->for($roomType)->create([
            'name' => 'Villa 101',
            'number' => 'V-101',
            'base_rate' => 15000,
        ]);
        $room->amenities()->attach($amenity->id, ['branch_id' => $branch->id]);
        $user = $this->userWithPermissions($branch, ['rooms.view', 'rooms.manage']);

        setPermissionsTeamId($branch->id);

        try {
            Livewire::actingAs($user)
                ->test('pages::rooms.categories.form', ['roomType' => $roomType])
                ->set('roomTypeName', 'Garden Suite')
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rooms.categories'));

            Livewire::actingAs($user)
                ->test('pages::rooms.amenities.form', ['amenity' => $amenity])
                ->set('amenityIcon', 'tree')
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rooms.amenities'));

            Livewire::actingAs($user)
                ->test('pages::rooms.form', ['room' => $room])
                ->set('roomName', 'Garden Suite 101')
                ->set('baseRate', '220.00')
                ->set('roomIsActive', false)
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rooms'));
        } finally {
            setPermissionsTeamId(null);
        }

        $this->assertSame('Garden Suite', $roomType->refresh()->name);
        $this->assertSame('tree', $amenity->refresh()->icon);
        $this->assertSame('Garden Suite 101', $room->refresh()->name);
        $this->assertSame(22000, $room->base_rate);
        $this->assertFalse($room->is_active);
        $this->assertModelExists($room);

        $this->assertDatabaseHas('activity_log', [
            'branch_id' => $branch->id,
            'subject_type' => RoomType::class,
            'subject_id' => $roomType->id,
            'event' => 'updated',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'branch_id' => $branch->id,
            'subject_type' => Amenity::class,
            'subject_id' => $amenity->id,
            'event' => 'updated',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'branch_id' => $branch->id,
            'subject_type' => Room::class,
            'subject_id' => $room->id,
            'event' => 'updated',
        ]);

        $this->actingAs($user)
            ->get(route('rooms.edit', $room))
            ->assertOk()
            ->assertSeeText('Edit room');
        $this->actingAs($user)
            ->get(route('rooms.categories.edit', $roomType))
            ->assertOk()
            ->assertSeeText('Edit room category');
        $this->actingAs($user)
            ->get(route('rooms.amenities.edit', $amenity))
            ->assertOk()
            ->assertSeeText('Edit amenity');
        $this->actingAs($user)
            ->get(route('rooms.create'))
            ->assertOk()
            ->assertSeeText('Add a room');
        $this->actingAs($user)
            ->get(route('rooms.categories.create'))
            ->assertOk()
            ->assertSeeText('Add room category');
        $this->actingAs($user)
            ->get(route('rooms.amenities.create'))
            ->assertOk()
            ->assertSeeText('Add amenity');
    }

    public function test_room_manager_cannot_edit_a_room_to_use_another_rooms_number(): void
    {
        $branch = Branch::factory()->create();
        $room = Room::factory()->for($branch)->create(['number' => 'V-101']);
        Room::factory()->for($branch)->create(['number' => 'V-102']);
        $user = $this->userWithPermissions($branch, ['rooms.view', 'rooms.manage']);

        setPermissionsTeamId($branch->id);

        try {
            Livewire::actingAs($user)
                ->test('pages::rooms.form', ['room' => $room])
                ->set('roomNumber', 'V-102')
                ->call('save')
                ->assertHasErrors('roomNumber');
        } finally {
            setPermissionsTeamId(null);
        }

        $this->assertDatabaseHas('rooms', [
            'id' => $room->id,
            'branch_id' => $branch->id,
            'number' => 'V-101',
        ]);
    }

    public function test_room_catalog_updates_cannot_target_another_branch(): void
    {
        $branch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        $foreignRoomType = RoomType::factory()->for($otherBranch)->create();
        $foreignAmenity = Amenity::factory()->for($otherBranch)->create();
        $foreignRoom = Room::factory()->for($otherBranch)->create();
        $foreignRoomName = $foreignRoom->name;
        $user = $this->userWithPermissions($branch, ['rooms.view', 'rooms.manage']);

        setPermissionsTeamId($branch->id);

        try {
            Livewire::actingAs($user)
                ->test('pages::rooms.categories.index')
                ->assertDontSee($foreignRoomType->name);

            Livewire::actingAs($user)
                ->test('pages::rooms.amenities.index')
                ->assertDontSee($foreignAmenity->name);

            Livewire::actingAs($user)
                ->test('pages::rooms.categories.form')
                ->set('roomTypeId', $foreignRoomType->id)
                ->call('save')
                ->assertNotFound();

            Livewire::actingAs($user)
                ->test('pages::rooms.amenities.form')
                ->set('amenityId', $foreignAmenity->id)
                ->call('save')
                ->assertNotFound();

            Livewire::actingAs($user)
                ->test('pages::rooms.form')
                ->set('roomId', $foreignRoom->id)
                ->call('save')
                ->assertNotFound();
        } finally {
            setPermissionsTeamId(null);
        }

        $this->actingAs($user)
            ->get(route('rooms.edit', $foreignRoom))
            ->assertNotFound();
        $this->actingAs($user)
            ->get(route('rooms.categories.edit', $foreignRoomType))
            ->assertNotFound();
        $this->actingAs($user)
            ->get(route('rooms.amenities.edit', $foreignAmenity))
            ->assertNotFound();

        $this->assertDatabaseHas('rooms', [
            'id' => $foreignRoom->id,
            'branch_id' => $otherBranch->id,
            'name' => $foreignRoomName,
        ]);
    }

    public function test_rate_manager_can_create_phase_two_rate_configuration(): void
    {
        $branch = Branch::factory()->create();
        $roomType = RoomType::factory()->for($branch)->create();
        $user = $this->userWithPermissions($branch, ['rates.view', 'rates.manage']);
        $startDate = now()->toDateString();
        $endDate = now()->addMonth()->toDateString();

        setPermissionsTeamId($branch->id);

        try {
            Livewire::actingAs($user)
                ->test('pages::rates.cancellation-policies.form')
                ->set('policyName', 'Flexible cancellation')
                ->set('freeCancelDays', 2)
                ->set('penaltyType', 'percent')
                ->set('penaltyValue', 50)
                ->set('noShowPenalty', '150.25')
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rates.cancellation-policies'));

            $policy = CancellationPolicy::query()->where('branch_id', $branch->id)->firstOrFail();

            Livewire::actingAs($user)
                ->test('pages::rates.cancellation-policies.form', ['cancellationPolicy' => $policy])
                ->set('penaltyType', 'fixed')
                ->set('penaltyValue', '125.75')
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rates.cancellation-policies'));

            Livewire::actingAs($user)
                ->test('pages::rates.rate-plans.form')
                ->set('ratePlanName', 'Flexible Rack')
                ->set('ratePlanCode', 'FLEX')
                ->set('ratePlanType', 'rack')
                ->set('mealPlan', 'breakfast')
                ->set('cancellationPolicyId', (string) $policy->id)
                ->set('isPublic', true)
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rates.rate-plans'));

            $ratePlan = RatePlan::query()->where('branch_id', $branch->id)->firstOrFail();

            Livewire::actingAs($user)
                ->test('pages::rates.promotions.form')
                ->set('promoRatePlanId', (string) $ratePlan->id)
                ->set('promoCode', 'SUMMER20')
                ->set('discountType', 'percent')
                ->set('discountValue', 20)
                ->set('validFrom', $startDate)
                ->set('validTo', $endDate)
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rates.promotions'));

            $promoCode = PromoCode::query()->where('branch_id', $branch->id)->firstOrFail();
            Livewire::actingAs($user)
                ->test('pages::rates.promotions.form', ['promoCode' => $promoCode])
                ->set('discountType', 'fixed')
                ->set('discountValue', '12.34')
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rates.promotions'));

            Livewire::actingAs($user)
                ->test('pages::rates.form')
                ->set('rateRoomTypeId', (string) $roomType->id)
                ->set('ratePlanId', (string) $ratePlan->id)
                ->set('rateStartDate', $startDate)
                ->set('rateEndDate', $endDate)
                ->set('rateDays', [1, 3, 5])
                ->set('ratePrice', '175.75')
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rates.seasonal-rates'));

            Livewire::actingAs($user)
                ->test('pages::rates.stay-restrictions.form')
                ->set('restrictionRoomTypeId', (string) $roomType->id)
                ->set('restrictionRatePlanId', (string) $ratePlan->id)
                ->set('restrictionStartDate', $startDate)
                ->set('restrictionEndDate', $endDate)
                ->set('minStay', '2')
                ->set('maxStay', '7')
                ->set('closedToArrival', true)
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rates.stay-restrictions'));

            Livewire::actingAs($user)
                ->test('pages::rates.taxes-service-charges.form')
                ->set('taxName', 'Local lodging tax')
                ->set('taxKind', 'tax')
                ->set('taxRateBps', 1200)
                ->set('taxAppliesTo', 'room')
                ->set('taxIsInclusive', false)
                ->set('taxIsActive', true)
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rates.taxes-service-charges'));
        } finally {
            setPermissionsTeamId(null);
        }

        $this->assertDatabaseHas('cancellation_policies', ['branch_id' => $branch->id, 'name' => 'Flexible cancellation']);
        $this->assertDatabaseHas('rate_plans', ['branch_id' => $branch->id, 'code' => 'FLEX']);
        $this->assertDatabaseHas('cancellation_policies', [
            'branch_id' => $branch->id,
            'penalty_type' => 'fixed',
            'penalty_value' => 12_575,
            'no_show_penalty' => 15_025,
        ]);
        $this->assertDatabaseHas('promo_codes', [
            'branch_id' => $branch->id,
            'code' => 'SUMMER20',
            'discount_type' => 'fixed',
            'discount_value' => 1_234,
        ]);
        $this->assertDatabaseHas('rates', [
            'branch_id' => $branch->id,
            'room_type_id' => $roomType->id,
            'days_of_week' => 21,
            'price' => 17_575,
        ]);
        $this->actingAs($user)
            ->get(route('rates.cancellation-policies'))
            ->assertOk()
            ->assertSeeText('PHP 125.75 fixed penalty')
            ->assertSeeText('PHP 150.25');
        $this->actingAs($user)
            ->get(route('rates.promotions'))
            ->assertOk()
            ->assertSeeText('PHP 12.34 discount');
        $this->actingAs($user)
            ->get(route('rates.seasonal-rates'))
            ->assertOk()
            ->assertSeeText('PHP 175.75');
        $this->assertDatabaseHas('rate_restrictions', ['branch_id' => $branch->id, 'room_type_id' => $roomType->id, 'min_stay' => 2]);
        $this->assertDatabaseHas('tax_rules', ['branch_id' => $branch->id, 'name' => 'Local lodging tax', 'rate_bps' => 1200]);
        $this->assertSame(1, PromoCode::query()->where('branch_id', $branch->id)->count());
        $this->assertSame(1, RateRestriction::query()->where('branch_id', $branch->id)->count());
        $this->assertSame(1, TaxRule::query()->where('branch_id', $branch->id)->count());
    }

    public function test_rates_page_has_navigation_to_each_configuration_section(): void
    {
        $branch = Branch::factory()->create();
        $user = $this->userWithPermissions($branch, ['rates.view']);

        $response = $this->actingAs($user)->get(route('rates'))->assertOk();

        foreach ([
            'rates.seasonal-rates' => 'Seasonal rates',
            'rates.rate-plans' => 'Rate plans',
            'rates.cancellation-policies' => 'Cancellation policies',
            'rates.stay-restrictions' => 'Stay restrictions',
            'rates.promotions' => 'Promotions',
            'rates.taxes-service-charges' => 'Taxes and service charges',
        ] as $routeName => $heading) {
            $response->assertSee(route($routeName));

            $this->actingAs($user)
                ->get(route($routeName))
                ->assertOk()
                ->assertSeeText($heading);
        }

        $this->actingAs($user)->get(route('rates.seasonal-rates.create'))->assertForbidden();
    }

    public function test_rate_manager_can_edit_each_branch_rate_configuration_record(): void
    {
        $branch = Branch::factory()->create();
        $roomType = RoomType::factory()->for($branch)->create();
        $ratePlan = RatePlan::factory()->for($branch)->create();
        $policy = CancellationPolicy::factory()->for($branch)->create();
        $rate = Rate::factory()->for($branch)->for($roomType)->for($ratePlan)->create();
        $restriction = RateRestriction::factory()->for($branch)->for($roomType)->for($ratePlan)->create();
        $promoCode = PromoCode::factory()->for($branch)->for($ratePlan)->create();
        $taxRule = TaxRule::factory()->for($branch)->create();
        $user = $this->userWithPermissions($branch, ['rates.view', 'rates.manage']);

        setPermissionsTeamId($branch->id);

        try {
            Livewire::actingAs($user)
                ->test('pages::rates.cancellation-policies.form', ['cancellationPolicy' => $policy])
                ->set('policyName', 'Updated cancellation policy')
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rates.cancellation-policies'));

            Livewire::actingAs($user)
                ->test('pages::rates.rate-plans.form', ['ratePlan' => $ratePlan])
                ->set('ratePlanName', 'Updated rate plan')
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rates.rate-plans'));

            Livewire::actingAs($user)
                ->test('pages::rates.promotions.form', ['promoCode' => $promoCode])
                ->set('discountType', 'percent')
                ->set('discountValue', 25)
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rates.promotions'));

            Livewire::actingAs($user)
                ->test('pages::rates.form', ['rate' => $rate])
                ->set('ratePrice', '220.00')
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rates.seasonal-rates'));

            Livewire::actingAs($user)
                ->test('pages::rates.stay-restrictions.form', ['rateRestriction' => $restriction])
                ->set('minStay', '3')
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rates.stay-restrictions'));

            Livewire::actingAs($user)
                ->test('pages::rates.taxes-service-charges.form', ['taxRule' => $taxRule])
                ->set('taxName', 'Updated tax rule')
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('rates.taxes-service-charges'));
        } finally {
            setPermissionsTeamId(null);
        }

        $this->assertSame('Updated cancellation policy', $policy->refresh()->name);
        $this->assertSame('Updated rate plan', $ratePlan->refresh()->name);
        $this->assertSame(25, $promoCode->refresh()->discount_value);
        $this->assertSame(22000, $rate->refresh()->price);
        $this->assertSame(3, $restriction->refresh()->min_stay);
        $this->assertSame('Updated tax rule', $taxRule->refresh()->name);
    }

    public function test_phase_two_factories_preserve_branch_relationships(): void
    {
        $promoCode = PromoCode::factory()->create();
        $rate = Rate::factory()->create();
        $restriction = RateRestriction::factory()->create();

        $this->assertSame($promoCode->ratePlan->branch_id, $promoCode->branch_id);
        $this->assertSame($rate->ratePlan->branch_id, $rate->branch_id);
        $this->assertSame($rate->roomType->branch_id, $rate->branch_id);
        $this->assertSame($restriction->roomType->branch_id, $restriction->branch_id);
    }

    public function test_room_manager_cannot_assign_another_branches_room_type_or_amenity(): void
    {
        $branch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        $foreignRoomType = RoomType::factory()->for($otherBranch)->create();
        $foreignAmenity = Amenity::factory()->for($otherBranch)->create();
        $user = $this->userWithPermissions($branch, ['rooms.view', 'rooms.manage']);

        setPermissionsTeamId($branch->id);

        try {
            Livewire::actingAs($user)
                ->test('pages::rooms.form')
                ->assertDontSee($foreignRoomType->name)
                ->assertDontSee($foreignAmenity->name);

            Livewire::actingAs($user)
                ->test('pages::rooms.form')
                ->set('roomTypeId', (string) $foreignRoomType->id)
                ->set('roomName', 'Unauthorized room')
                ->set('roomNumber', 'X-404')
                ->set('amenityIds', [$foreignAmenity->id])
                ->call('save')
                ->assertHasErrors(['roomTypeId', 'amenityIds.0']);
        } finally {
            setPermissionsTeamId(null);
        }

        $this->assertDatabaseMissing('rooms', [
            'branch_id' => $branch->id,
            'number' => 'X-404',
        ]);
    }

    public function test_room_capacity_cannot_be_less_than_its_guest_limits(): void
    {
        $branch = Branch::factory()->create();
        $user = $this->userWithPermissions($branch, ['rooms.view', 'rooms.manage']);

        setPermissionsTeamId($branch->id);

        try {
            Livewire::actingAs($user)
                ->test('pages::rooms.form')
                ->set('roomName', 'Small room')
                ->set('roomNumber', 'S-101')
                ->set('maxAdults', 2)
                ->set('maxChildren', 2)
                ->set('maxOccupancy', 3)
                ->call('save')
                ->assertHasErrors('maxOccupancy')
                ->assertSeeText('Maximum occupancy must cover the maximum adults and children.');
        } finally {
            setPermissionsTeamId(null);
        }

        $this->assertDatabaseMissing('rooms', [
            'branch_id' => $branch->id,
            'number' => 'S-101',
        ]);
    }

    public function test_rate_manager_cannot_create_rates_for_another_branch(): void
    {
        $branch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        $roomType = RoomType::factory()->for($branch)->create();
        $foreignRoomType = RoomType::factory()->for($otherBranch)->create();
        $ratePlan = RatePlan::factory()->for($branch)->create();
        $foreignRatePlan = RatePlan::factory()->for($otherBranch)->create();
        $user = $this->userWithPermissions($branch, ['rates.view', 'rates.manage']);
        $startDate = now()->toDateString();
        $endDate = now()->addMonth()->toDateString();

        setPermissionsTeamId($branch->id);

        try {
            $component = Livewire::actingAs($user)
                ->test('pages::rates.form')
                ->assertDontSee($foreignRoomType->name)
                ->assertDontSee($foreignRatePlan->code)
                ->set('rateRoomTypeId', (string) $foreignRoomType->id)
                ->set('ratePlanId', (string) $ratePlan->id)
                ->set('rateStartDate', $startDate)
                ->set('rateEndDate', $endDate)
                ->set('ratePrice', '175.00')
                ->call('save')
                ->assertHasErrors('rateRoomTypeId');

            $component
                ->set('rateRoomTypeId', (string) $roomType->id)
                ->set('ratePlanId', (string) $foreignRatePlan->id)
                ->call('save')
                ->assertHasErrors('ratePlanId');

            $component
                ->set('ratePlanId', (string) $ratePlan->id)
                ->call('save')
                ->assertHasNoErrors();
        } finally {
            setPermissionsTeamId(null);
        }

        $this->actingAs($user)
            ->get(route('rates'))
            ->assertOk()
            ->assertSeeText('Rates and restrictions');

        $this->assertDatabaseHas('rates', [
            'branch_id' => $branch->id,
            'room_type_id' => $roomType->id,
            'rate_plan_id' => $ratePlan->id,
            'stay_type' => 'night',
            'days_of_week' => 127,
            'price' => 17500,
        ]);
        $rate = Rate::query()->where('branch_id', $branch->id)->firstOrFail();

        $this->assertSame($startDate, $rate->start_date->toDateString());
        $this->assertSame($endDate, $rate->end_date->toDateString());
        $this->assertSame(1, Rate::query()->where('branch_id', $branch->id)->count());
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

        setPermissionsTeamId($branch->id);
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
