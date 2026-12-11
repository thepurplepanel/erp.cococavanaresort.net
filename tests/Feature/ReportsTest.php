<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Folio;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use App\Services\NightAuditService;
use App\Services\ReportService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_permissions_apply_to_the_page_and_exports(): void
    {
        $branch = Branch::factory()->create();
        $user = $this->userWithPermissions($branch, ['reports.operations']);
        $params = ['type' => 'revenue', 'from' => '2026-12-01', 'to' => '2026-12-31'];

        $this->get(route('reports'))->assertRedirect();
        $this->actingAs($user)->get(route('reports'))->assertOk();
        $this->actingAs($user)->get(route('reports.export', $params))->assertForbidden();
        $this->actingAs($user)->get(route('reports.print', $params))->assertForbidden();
        $this->actingAs($user)->get(route('reports.export', ['type' => 'summary'] + array_diff_key($params, ['type' => true])))->assertForbidden();
    }

    public function test_report_selection_keeps_branch_permissions_on_livewire_updates(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $user = $this->userWithPermissions($branch, ['reports.operations']);
        $page = $this->actingAs($user)->get(route('reports'))->assertOk();
        preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
        $snapshot = collect($matches[1])
            ->map(fn (string $encoded): string => html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5, 'UTF-8'))
            ->first(fn (string $value): bool => (json_decode($value, true)['memo']['name'] ?? null) === 'pages::reports');
        $this->assertNotNull($snapshot);
        $payload = ['components' => [[
            'snapshot' => $snapshot,
            'updates' => ['type' => 'reservations'],
            'calls' => [],
        ]]];

        $this->actingAs($user->fresh())->withHeader('X-Livewire', 'true')
            ->postJson(app('livewire')->getUpdateUri(), $payload)
            ->assertOk()->assertJsonPath('components.0.effects.html', fn ($html): bool => str_contains($html, 'Reservations'));

        $payload['components'][0]['updates']['type'] = 'revenue';
        $payload['components'][0]['calls'] = [['path' => '', 'method' => 'applyFilters', 'params' => []]];
        $this->actingAs($user->fresh())->withHeader('X-Livewire', 'true')
            ->postJson(app('livewire')->getUpdateUri(), $payload)->assertForbidden();

        $otherBranch = Branch::factory()->create(['timezone' => 'UTC']);
        $user->branches()->attach($otherBranch);
        $user->switchToBranch($otherBranch);
        $payload['components'][0]['updates']['type'] = 'reservations';
        $this->actingAs($user->fresh())->withHeader('X-Livewire', 'true')
            ->postJson(app('livewire')->getUpdateUri(), $payload)->assertForbidden();

        $user->switchToBranch($branch);
        setPermissionsTeamId($branch->id);
        $user->revokePermissionTo('reports.operations');
        setPermissionsTeamId(null);
        $this->actingAs($user->fresh())->withHeader('X-Livewire', 'true')
            ->postJson(app('livewire')->getUpdateUri(), $payload)->assertForbidden();
    }

    public function test_reservation_reports_scope_branches_and_escape_csv_formulas(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $user = $this->userWithPermissions($branch, ['reports.operations']);
        $reservation = Reservation::factory()->for($branch)->create(['code' => 'LOCAL-ONE', 'total_amount' => 99999]);
        $reservation->guest->update(['first_name' => '=danger', 'last_name' => 'Guest']);
        Reservation::factory()->create(['code' => 'OTHER-BRANCH']);
        $params = ['type' => 'reservations', 'from' => '2026-12-10', 'to' => '2026-12-10'];

        $response = $this->actingAs($user)->get(route('reports.export', $params))->assertOk()->assertDownload();
        $content = $response->streamedContent();

        $this->assertStringContainsString('LOCAL-ONE', $content);
        $this->assertStringContainsString("'=danger Guest", $content);
        $this->assertStringNotContainsString('OTHER-BRANCH', $content);
        $this->assertStringNotContainsString('Booking value', $content);
    }

    public function test_printed_reports_escape_guest_names(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $user = $this->userWithPermissions($branch, ['reports.operations']);
        $reservation = Reservation::factory()->for($branch)->create();
        $reservation->guest->update(['first_name' => '<script>alert(1)</script>', 'last_name' => 'Guest']);

        $this->actingAs($user)->get(route('reports.print', [
            'type' => 'reservations', 'from' => '2026-12-10', 'to' => '2026-12-10',
        ]))->assertOk()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_report_page_renders_each_report_and_limits_date_ranges(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $user = $this->userWithPermissions($branch, ['reports.operations', 'reports.finance']);
        setPermissionsTeamId($branch->id);

        foreach (array_keys(app(ReportService::class)->types()) as $type) {
            Livewire::actingAs($user)->test('pages::reports')
                ->set('type', $type)->call('applyFilters')->assertHasNoErrors();
        }

        Livewire::actingAs($user)->test('pages::reports')
            ->set('from', '2020-01-01')->call('applyFilters')->assertHasErrors(['to']);
        setPermissionsTeamId(null);
    }

    public function test_financial_reports_exclude_voids_and_keep_payments_separate_from_revenue(): void
    {
        $branch = Branch::factory()->create(['timezone' => 'UTC', 'currency' => 'PHP']);
        $user = $this->userWithPermissions($branch, ['reports.finance']);
        $folio = Folio::factory()->for($branch)->create(['folio_no' => 'FOL-TEST']);
        $branch->folioItems()->create(['folio_id' => $folio->id, 'type' => 'charge', 'description' => 'Stay', 'quantity' => 1,
            'unit_amount' => 10000, 'amount' => 10000, 'tax_amount' => 1200, 'service_amount' => 500, 'posted_on' => '2026-12-10']);
        $branch->folioItems()->create(['folio_id' => $folio->id, 'type' => 'charge', 'description' => 'Void', 'quantity' => 1,
            'unit_amount' => 9000, 'amount' => 9000, 'tax_amount' => 0, 'service_amount' => 0, 'posted_on' => '2026-12-10', 'voided_at' => now()]);
        $method = $branch->paymentMethods()->create(['name' => 'Cash', 'type' => 'cash', 'is_active' => true]);
        $branch->payments()->create(['folio_id' => $folio->id, 'payment_method_id' => $method->id,
            'type' => 'deposit', 'status' => 'completed', 'amount' => 5000, 'paid_at' => '2026-12-10 10:00:00']);
        $branch->payments()->create(['folio_id' => $folio->id, 'payment_method_id' => $method->id,
            'type' => 'refund', 'status' => 'completed', 'amount' => 1000, 'paid_at' => '2026-12-10 11:00:00']);
        $creditFolio = Folio::factory()->for($branch)->create(['folio_no' => 'FOL-CREDIT']);
        $branch->payments()->create(['folio_id' => $creditFolio->id, 'payment_method_id' => $method->id,
            'type' => 'deposit', 'status' => 'completed', 'amount' => 2000, 'paid_at' => '2026-12-09 11:00:00']);
        Folio::factory()->for($branch)->create(['folio_no' => 'FOL-ZERO']);
        $params = ['from' => '2026-12-10', 'to' => '2026-12-10'];

        $this->actingAs($user)->get(route('reports.print', ['type' => 'revenue'] + $params))
            ->assertOk()->assertSeeText('PHP net 100.00 + tax 12.00 + service 5.00.');
        $this->actingAs($user)->get(route('reports.print', ['type' => 'payments'] + $params))
            ->assertOk()->assertSeeText('Deposit: PHP 50.00.')->assertSeeText('Refund: PHP 10.00.');
        $this->actingAs($user)->get(route('reports.print', ['type' => 'balances'] + $params))
            ->assertOk()->assertSeeText('PHP due 77.00; credit 20.00.')->assertSeeText('FOL-CREDIT')->assertDontSee('FOL-ZERO');
    }

    public function test_audit_captures_current_day_occupancy_once_but_does_not_invent_past_snapshots(): void
    {
        $this->travelTo('2026-12-10 15:00:00');
        $branch = Branch::factory()->create(['timezone' => 'Asia/Manila', 'currency' => 'PHP']);
        $room = Room::factory()->for($branch)->create(['is_active' => true, 'status' => 'available', 'stay_types' => 'night']);
        Room::factory()->for($branch)->create(['is_active' => true, 'status' => 'out_of_order', 'stay_types' => 'night']);
        Room::factory()->for($branch)->create(['is_active' => true, 'status' => 'available', 'stay_types' => 'day']);
        $blocked = Room::factory()->for($branch)->create(['is_active' => true, 'status' => 'available', 'stay_types' => 'both']);
        $branch->roomBlocks()->create(['room_id' => $blocked->id, 'block_date' => '2026-12-11', 'period' => 'am']);
        $plan = RatePlan::factory()->for($branch)->create();
        $reservation = Reservation::factory()->for($branch)->create(['status' => 'checked_in', 'check_in' => '2026-12-10', 'check_out' => '2026-12-11']);
        $reservationRoom = $branch->reservationRooms()->create(['reservation_id' => $reservation->id, 'room_id' => $room->id,
            'rate_plan_id' => $plan->id, 'stay_type' => 'night', 'check_in' => '2026-12-10', 'check_out' => '2026-12-11',
            'adults' => 1, 'children' => 0, 'infants' => 0, 'extra_adults' => 0, 'extra_children' => 0,
            'extra_amount' => 0, 'total_amount' => 10000, 'status' => 'in_house']);
        $branch->roomNights()->create(['room_id' => $room->id, 'reservation_room_id' => $reservationRoom->id,
            'stay_date' => '2026-12-10', 'rate_amount' => 10000, 'status' => 'occupied']);
        $service = app(NightAuditService::class);

        $service->run($branch, CarbonImmutable::parse('2026-12-10', 'Asia/Manila'), null);
        $service->run($branch, CarbonImmutable::parse('2026-12-10', 'Asia/Manila'), null);
        $service->run($branch, CarbonImmutable::parse('2026-12-09', 'Asia/Manila'), null);

        $this->assertDatabaseCount('report_occupancy_snapshots', 1);
        $this->assertDatabaseHas('report_occupancy_snapshots', ['branch_id' => $branch->id, 'business_date' => '2026-12-10',
            'sellable_rooms' => 1, 'occupied_rooms' => 1, 'unavailable_occupied_rooms' => 0,
            'out_of_order_rooms' => 1, 'day_only_rooms' => 1, 'manual_blocked_rooms' => 1]);

        $user = $this->userWithPermissions($branch, ['reports.operations', 'reports.finance']);
        $this->actingAs($user)->get(route('reports.print', ['type' => 'summary', 'from' => '2026-12-10', 'to' => '2026-12-10']))
            ->assertOk()->assertSeeText('Estimated ADR: 100.00; estimated RevPAR: 100.00.');
    }

    public function test_populated_report_pages_and_audit_reconciliation_render_correctly(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC', 'currency' => 'PHP']);
        $user = $this->userWithPermissions($branch, ['reports.operations', 'reports.finance']);
        $folio = Folio::factory()->for($branch)->create(['folio_no' => 'FOL-AUDIT']);
        $branch->folioItems()->create(['folio_id' => $folio->id, 'type' => 'charge', 'description' => 'Audit charge',
            'quantity' => 1, 'unit_amount' => 10000, 'amount' => 10000, 'tax_amount' => 1200, 'service_amount' => 0, 'posted_on' => '2026-12-10']);
        $method = $branch->paymentMethods()->create(['name' => 'Cash', 'type' => 'cash', 'is_active' => true]);
        $branch->payments()->create(['folio_id' => $folio->id, 'payment_method_id' => $method->id,
            'type' => 'payment', 'status' => 'completed', 'amount' => 5000, 'paid_at' => '2026-12-10 10:00:00']);
        $branch->payments()->create(['folio_id' => $folio->id, 'payment_method_id' => $method->id,
            'type' => 'refund', 'status' => 'completed', 'amount' => 1000, 'paid_at' => '2026-12-10 11:00:00']);
        app(NightAuditService::class)->run($branch, CarbonImmutable::parse('2026-12-10', 'UTC'), null);
        $params = ['type' => 'audits', 'from' => '2026-12-10', 'to' => '2026-12-10'];

        $report = app(ReportService::class);
        $row = $report->query($branch, 'audits', $params['from'], $params['to'])->first();
        $this->assertSame(11200, (int) $row->value);
        $this->assertSame(4000, (int) $row->tax);
        $this->actingAs($user)->get(route('reports.print', $params))->assertOk()->assertSeeText('112.00')->assertSeeText('40.00');
        setPermissionsTeamId($branch->id);
        Livewire::actingAs($user)->test('pages::reports')
            ->set('type', 'revenue')->call('applyFilters')->assertSee('Audit charge')->assertSee('100.00');
        setPermissionsTeamId(null);
    }

    public function test_invalid_cross_branch_filters_are_rejected(): void
    {
        $branch = Branch::factory()->create();
        $user = $this->userWithPermissions($branch, ['reports.operations']);
        $otherBranch = Branch::factory()->create();
        $roomType = $otherBranch->roomTypes()->create(['name' => 'Other branch', 'code' => 'OTHER', 'is_active' => true]);

        $this->actingAs($user)->get(route('reports.export', [
            'type' => 'reservations', 'from' => '2026-12-01', 'to' => '2026-12-31', 'room_type' => $roomType->id,
        ]))->assertInvalid(['room_type']);
    }

    public function test_forecast_excludes_day_stays_and_cancelled_bookings(): void
    {
        $this->travelTo('2026-12-09 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $plan = RatePlan::factory()->for($branch)->create();
        foreach ([
            ['confirmed', 'night'],
            ['cancelled', 'night'],
            ['confirmed', 'day'],
        ] as [$status, $stayType]) {
            $reservation = Reservation::factory()->for($branch)->create(['status' => $status]);
            $room = Room::factory()->for($branch)->create();
            $reservationRoom = $branch->reservationRooms()->create([
                'reservation_id' => $reservation->id, 'room_id' => $room->id, 'rate_plan_id' => $plan->id,
                'stay_type' => $stayType, 'check_in' => '2026-12-10', 'check_out' => '2026-12-11',
                'adults' => 1, 'children' => 0, 'infants' => 0, 'extra_adults' => 0, 'extra_children' => 0,
                'extra_amount' => 0, 'total_amount' => 10000, 'status' => 'reserved',
            ]);
            $branch->roomNights()->create([
                'room_id' => $room->id, 'reservation_room_id' => $reservationRoom->id,
                'stay_date' => '2026-12-10', 'rate_amount' => 10000, 'status' => 'held',
            ]);
            if ($status === 'confirmed') {
                $branch->roomBlocks()->create(['room_id' => $room->id, 'block_date' => '2026-12-10', 'period' => 'pm',
                    'reservation_room_id' => $reservationRoom->id]);
            }
        }

        $rows = app(ReportService::class)->forecast($branch, '2026-12-10', '2026-12-10');

        $this->assertCount(1, $rows);
        $this->assertSame(1, $rows->first()->confirmed);
        $this->assertSame(3, $rows->first()->capacity);
        $this->assertSame(1, $rows->first()->available);

        $user = $this->userWithPermissions($branch, ['reports.operations']);
        $params = ['type' => 'forecast', 'from' => '2026-12-10', 'to' => '2026-12-10'];
        setPermissionsTeamId($branch->id);
        Livewire::actingAs($user)->test('pages::reports')
            ->set('type', 'forecast')->set('from', $params['from'])->set('to', $params['to'])
            ->call('applyFilters')->assertHasNoErrors()->assertSee('2026-12-10');
        $this->actingAs($user)->get(route('reports.print', $params))
            ->assertOk()->assertSeeText('2026-12-10')->assertSeeText('Available overnight');
        $csv = $this->actingAs($user)->get(route('reports.export', $params))->assertOk()->streamedContent();
        $this->assertStringContainsString('2026-12-10,3,1,0,1,0', $csv);
        setPermissionsTeamId(null);
    }

    public function test_reservation_creation_dates_use_branch_local_day_boundaries(): void
    {
        $branch = Branch::factory()->create(['timezone' => 'Asia/Manila']);
        Reservation::factory()->for($branch)->create(['code' => 'LOCAL-DEC10', 'created_at' => '2026-12-10 15:59:59']);
        Reservation::factory()->for($branch)->create(['code' => 'LOCAL-DEC11', 'created_at' => '2026-12-10 16:00:00']);

        $rows = app(ReportService::class)->query($branch, 'reservations', '2026-12-10', '2026-12-10')->pluck('reference');

        $this->assertSame(['LOCAL-DEC10'], $rows->all());
    }

    public function test_revenue_reversals_are_reported_on_their_posted_date_and_currency_is_not_mixed(): void
    {
        $branch = Branch::factory()->create(['currency' => 'PHP']);
        $folio = Folio::factory()->for($branch)->create(['currency' => 'PHP']);
        $item = $branch->folioItems()->create(['folio_id' => $folio->id, 'type' => 'charge', 'description' => 'Charge', 'quantity' => 1,
            'unit_amount' => 10000, 'amount' => 10000, 'tax_amount' => 1000, 'service_amount' => 0, 'posted_on' => '2026-12-09',
            'source_type' => 'room_night']);
        $branch->folioItems()->create(['folio_id' => $folio->id, 'type' => 'reversal', 'description' => 'Reversal', 'quantity' => 1,
            'unit_amount' => -10000, 'amount' => -10000, 'tax_amount' => -1000, 'service_amount' => 0, 'posted_on' => '2026-12-10',
            'reverses_item_id' => $item->id]);
        $branch->folioItems()->create(['folio_id' => $folio->id, 'type' => 'charge', 'description' => 'Other charge', 'quantity' => 1,
            'unit_amount' => 2500, 'amount' => 2500, 'tax_amount' => 0, 'service_amount' => 0, 'posted_on' => '2026-12-10']);
        $otherCurrency = Folio::factory()->for($branch)->create(['currency' => 'USD']);
        $branch->folioItems()->create(['folio_id' => $otherCurrency->id, 'type' => 'charge', 'description' => 'Other currency', 'quantity' => 1,
            'unit_amount' => 3000, 'amount' => 3000, 'tax_amount' => 0, 'service_amount' => 0, 'posted_on' => '2026-12-10']);
        $reports = app(ReportService::class);
        $query = $reports->query($branch, 'revenue', '2026-12-10', '2026-12-10');

        $summaries = $reports->summaries($query, 'revenue', '2026-12-10', '2026-12-10', $branch, true);

        $this->assertContains('PHP net -75.00 + tax -10.00 + service 0.00.', $summaries);
        $this->assertContains('USD net 30.00 + tax 0.00 + service 0.00.', $summaries);
        $this->assertContains('Room net: PHP -100.00.', $summaries);
        $this->assertContains('Other net: PHP 25.00.', $summaries);
        $this->assertContains('Other net: USD 30.00.', $summaries);
    }

    public function test_report_pagination_does_not_limit_csv_export(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $user = $this->userWithPermissions($branch, ['reports.operations']);
        $bookings = Reservation::factory()->for($branch)->count(26)->create();
        $first = $bookings->first()->code;
        $last = $bookings->last()->code;
        setPermissionsTeamId($branch->id);

        Livewire::actingAs($user)->test('pages::reports')
            ->set('type', 'reservations')->call('applyFilters')
            ->assertSee($last)->assertDontSee($first)
            ->call('nextPage')->assertSee($first)->assertDontSee($last);
        setPermissionsTeamId(null);
        $params = ['type' => 'reservations', 'from' => '2026-12-10', 'to' => '2026-12-10'];
        $this->actingAs($user)->get(route('reports.print', ['page' => 1] + $params))->assertOk()->assertSeeText('Page 1 of 2');
        $content = $this->actingAs($user)->get(route('reports.export', $params))->assertOk()->streamedContent();

        $this->assertStringContainsString($first, $content);
        $this->assertStringContainsString($last, $content);
    }

    public function test_reservation_filters_match_source_status_company_promotion_and_room_type(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $roomType = $branch->roomTypes()->create(['name' => 'Suite', 'code' => 'STE', 'is_active' => true]);
        $room = Room::factory()->for($branch)->create(['room_type_id' => $roomType->id]);
        $plan = RatePlan::factory()->for($branch)->create();
        $promotion = $branch->promoCodes()->create([
            'rate_plan_id' => $plan->id, 'code' => 'SUMMER', 'discount_type' => 'percent',
            'discount_value' => 10, 'is_active' => true,
        ]);
        $company = Company::factory()->create(['organization_id' => $branch->organization_id]);
        $reservation = Reservation::factory()->for($branch)->create([
            'code' => 'MATCHING', 'source' => 'facebook', 'status' => 'confirmed',
            'company_id' => $company->id, 'promo_code_id' => $promotion->id,
        ]);
        $branch->reservationRooms()->create([
            'reservation_id' => $reservation->id, 'room_id' => $room->id, 'rate_plan_id' => $plan->id,
            'stay_type' => 'night', 'check_in' => '2026-12-11', 'check_out' => '2026-12-12',
            'adults' => 1, 'children' => 0, 'infants' => 0, 'extra_adults' => 0, 'extra_children' => 0,
            'extra_amount' => 0, 'total_amount' => 10000, 'status' => 'reserved',
        ]);
        Reservation::factory()->for($branch)->create(['code' => 'NOT-MATCHING', 'source' => 'phone']);
        $filters = ['source' => 'facebook', 'status' => 'confirmed', 'room_type' => $roomType->id,
            'company' => $company->id, 'promotion' => $promotion->id];

        $rows = app(ReportService::class)->query($branch, 'reservations', '2026-12-10', '2026-12-10', $filters)->pluck('reference');

        $this->assertSame(['MATCHING'], $rows->all());
    }

    public function test_management_metrics_are_unavailable_when_occupied_rooms_are_not_sellable(): void
    {
        $branch = Branch::factory()->create(['currency' => 'PHP']);
        DB::table('report_occupancy_snapshots')->insert([
            'branch_id' => $branch->id, 'business_date' => '2026-12-10', 'sellable_rooms' => 1,
            'occupied_rooms' => 1, 'unavailable_occupied_rooms' => 1, 'out_of_order_rooms' => 1,
            'blocked_rooms' => 0, 'inactive_rooms' => 0, 'day_only_rooms' => 0,
            'manual_blocked_rooms' => 0, 'captured_at' => '2026-12-10 12:00:00',
        ]);
        $reports = app(ReportService::class);
        $query = $reports->query($branch, 'summary', '2026-12-10', '2026-12-10');

        $summary = $reports->summaries($query, 'summary', '2026-12-10', '2026-12-10', $branch, true);

        $this->assertContains('Occupied rooms marked unavailable: 1.', $summary);
        $this->assertContains('Estimated ADR: N/A; estimated RevPAR: N/A.', $summary);
    }

    /** @param array<int, string> $permissions */
    private function userWithPermissions(Branch $branch, array $permissions): User
    {
        app(PermissionSeeder::class)->run();
        $user = User::factory()->create();
        $user->branches()->attach($branch);
        $user->switchToBranch($branch);
        setPermissionsTeamId($branch->id);
        $user->givePermissionTo(Permission::query()->whereIn('name', $permissions)->get());
        setPermissionsTeamId(null);

        return $user;
    }
}
