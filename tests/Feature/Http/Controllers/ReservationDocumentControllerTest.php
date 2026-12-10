<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\PaymentType;
use App\Enums\ReservationStatus;
use App\Models\Branch;
use App\Models\Folio;
use App\Models\Guest;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ReservationDocumentControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmed_reservation_renders_a_printable_confirmation_and_list_link(): void
    {
        $branch = Branch::factory()->create([
            'name' => 'Coco Cavana Resort',
            'address' => 'Hugom, San Juan, Batangas',
            'phone' => '0962 406 1415',
            'facebook_url' => 'https://facebook.com/cococavana',
            'instagram_url' => 'https://instagram.com/cococavana',
        ]);
        $branchLogoPath = 'branches/'.$branch->getKey().'/logos/branch.png';
        $branch->update(['logo_path' => $branchLogoPath]);
        $guest = Guest::factory()->create([
            'organization_id' => $branch->organization_id,
            'first_name' => '<script>alert(1)</script>',
            'last_name' => 'Guest',
        ]);
        $reservation = Reservation::factory()->for($branch)->create([
            'guest_id' => $guest->getKey(),
            'status' => ReservationStatus::Confirmed,
            'code' => 'RES-CONFIRMED-01',
            'check_in' => '2027-01-02',
            'check_out' => '2027-01-04',
            'source' => 'website',
            'adults' => 2,
            'children' => 1,
            'total_amount' => 10_000,
            'deposit_required' => 5_000,
        ]);
        $reservationRoom = ReservationRoom::factory()->for($reservation)->create([
            'total_amount' => 10_000,
        ]);
        $reservationRoom->room()->update(['name' => 'Garden Room', 'number' => 'G-01']);
        $reservationRoom->guests()->attach($guest->getKey(), ['is_primary' => true]);
        $folio = Folio::factory()->for($branch)->create([
            'reservation_id' => $reservation->getKey(),
            'guest_id' => $guest->getKey(),
        ]);
        Payment::factory()->for($folio)->create([
            'type' => PaymentType::Deposit,
            'amount' => 5_000,
        ]);
        $user = $this->userWithPermissions($branch, ['reservations.view']);

        $this->actingAs($user)
            ->get(route('reservations.confirmation', $reservation))
            ->assertOk()
            ->assertSeeText('Coco Cavana Resort')
            ->assertSeeText('RES-CONFIRMED-01')
            ->assertSeeText('G-01')
            ->assertSeeText('PHP 50.00')
            ->assertSeeText('PHP 50.00')
            ->assertSee('src="'.asset('storage/'.$branchLogoPath).'"', false)
            ->assertSeeText('https://facebook.com/cococavana')
            ->assertSeeText('https://instagram.com/cococavana')
            ->assertDontSee('href="https://facebook.com/cococavana"', false)
            ->assertSeeText('Facebook')
            ->assertSeeText('Instagram')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);

        $this->get(route('reservations'))
            ->assertOk()
            ->assertSee(route('reservations.confirmation', $reservation), false)
            ->assertSee(route('reservations.registration', $reservation), false);

        $this->get(route('reservations.registration', $reservation))
            ->assertOk()
            ->assertSeeText('Registration Form')
            ->assertSeeText('Booking Details')
            ->assertSeeText('RES-CONFIRMED-01')
            ->assertSeeText('Guest')
            ->assertSeeText('January 2, 2027')
            ->assertSeeText('2 Adults, 1 Kids')
            ->assertSeeText('website')
            ->assertSeeText('G-01')
            ->assertSeeText('Garden Room')
            ->assertSeeText('Guest List')
            ->assertSeeText('Terms and Conditions')
            ->assertSeeText('Pool Rules')
            ->assertSeeText('Signature Over Printed Name')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_pending_reservation_cannot_be_printed_as_confirmed(): void
    {
        $branch = Branch::factory()->create();
        $reservation = Reservation::factory()->for($branch)->create([
            'status' => ReservationStatus::Pending,
        ]);
        $user = $this->userWithPermissions($branch, ['reservations.view']);

        $this->actingAs($user)
            ->get(route('reservations.confirmation', $reservation))
            ->assertNotFound();
        $this->get(route('reservations.registration', $reservation))
            ->assertNotFound();
    }

    public function test_reservation_confirmation_is_scoped_to_the_current_branch(): void
    {
        $branch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        $reservation = Reservation::factory()->for($otherBranch)->create([
            'status' => ReservationStatus::Confirmed,
        ]);
        $user = $this->userWithPermissions($branch, ['reservations.view']);

        $this->actingAs($user)
            ->get(route('reservations.confirmation', $reservation))
            ->assertNotFound();
        $this->get(route('reservations.registration', $reservation))
            ->assertNotFound();
    }

    public function test_reservation_confirmation_requires_view_permission(): void
    {
        $branch = Branch::factory()->create();
        $reservation = Reservation::factory()->for($branch)->create([
            'status' => ReservationStatus::Confirmed,
        ]);
        $user = User::factory()->create();
        $user->branches()->attach($branch);
        $user->switchToBranch($branch);

        $this->actingAs($user)
            ->get(route('reservations.confirmation', $reservation))
            ->assertForbidden();
        $this->get(route('reservations.registration', $reservation))
            ->assertForbidden();
    }

    public function test_registration_form_redirects_unauthenticated_users_to_login(): void
    {
        $branch = Branch::factory()->create();
        $reservation = Reservation::factory()->for($branch)->create([
            'status' => ReservationStatus::Confirmed,
        ]);

        $this->get(route('reservations.registration', $reservation))
            ->assertRedirect(route('login'));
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
