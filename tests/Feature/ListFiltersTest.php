<?php

namespace Tests\Feature;

use App\Models\Consolidation;
use App\Models\ConsolidationItem;
use App\Models\Preregistration;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ListFiltersTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['agency_id' => null]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function package(string $tracking, string $status, array $extra = []): Preregistration
    {
        return Preregistration::create(array_merge([
            'intake_type' => 'COURIER',
            'tracking_external' => $tracking,
            'warehouse_code' => 'WH-'.$tracking,
            'label_name' => $status === 'PHOTO_PENDING' ? '[PENDIENTE]' : 'Cliente',
            'service_type' => 'AIR',
            'status' => $status,
        ], $extra));
    }

    public function test_pending_filter_lists_pending_packages_even_inside_a_sack(): void
    {
        $this->package('PENDLOOSE01', 'PHOTO_PENDING');
        $inSack = $this->package('PENDSACK02', 'PHOTO_PENDING');
        $this->package('RECEIVED03', 'RECEIVED_MIAMI');
        $sack = Consolidation::create(['code' => 'SAC-1', 'service_type' => 'AIR', 'status' => 'OPEN']);
        ConsolidationItem::create(['consolidation_id' => $sack->id, 'preregistration_id' => $inSack->id]);

        $this->actingAs($this->user)->get(route('preregistrations.index', ['status' => 'PHOTO_PENDING']))
            ->assertOk()
            ->assertSee('PENDLOOSE01')
            ->assertSee('PENDSACK02')
            ->assertDontSee('RECEIVED03');
    }

    public function test_phone_view_has_pending_chip_and_warns_about_hidden_filters(): void
    {
        $this->actingAs($this->user)->get(route('preregistrations.index', ['search' => '']))
            ->assertOk()
            ->assertSee('status=PHOTO_PENDING', false)
            ->assertDontSee('Hay otros filtros activos');

        $this->actingAs($this->user)->get(route('preregistrations.index', ['intake_type' => 'DROP_OFF']))
            ->assertOk()
            ->assertSee('Hay otros filtros activos');
    }

    public function test_date_filter_uses_the_local_day_not_utc(): void
    {
        // 9:30 pm del 10 de diciembre en Miami = 02:30 UTC del 11.
        $late = $this->package('LATEEVENING1', 'RECEIVED_MIAMI');
        $late->forceFill(['created_at' => Carbon::parse('2026-12-11 02:30:00', 'UTC')])->save();
        $next = $this->package('NEXTMORNING2', 'RECEIVED_MIAMI');
        $next->forceFill(['created_at' => Carbon::parse('2026-12-11 14:00:00', 'UTC')])->save();

        foreach (['preregistrations.index', 'packages.index'] as $route) {
            $this->actingAs($this->user)->get(route($route, ['date_from' => '2026-12-10', 'date_to' => '2026-12-10']))
                ->assertOk()
                ->assertSee('LATEEVENING1')
                ->assertDontSee('NEXTMORNING2');

            $this->actingAs($this->user)->get(route($route, ['date_from' => '2026-12-11', 'date_to' => '2026-12-11']))
                ->assertOk()
                ->assertSee('NEXTMORNING2')
                ->assertDontSee('LATEEVENING1');
        }
    }

    public function test_invalid_dates_are_ignored(): void
    {
        $this->package('ANYPACKAGE1', 'RECEIVED_MIAMI');

        $this->actingAs($this->user)->get(route('preregistrations.index', ['date_from' => 'xx', 'date_to' => '2026-02-31']))
            ->assertOk()
            ->assertSee('ANYPACKAGE1');
    }

    public function test_consolidation_received_filter_uses_nic_scans(): void
    {
        $done = Consolidation::create(['code' => 'SAC-DONE', 'service_type' => 'AIR', 'status' => 'SENT']);
        ConsolidationItem::create(['consolidation_id' => $done->id, 'preregistration_id' => $this->package('P1', 'IN_WAREHOUSE_NIC')->id, 'scanned_at' => now()]);

        $sea = Consolidation::create(['code' => 'CNT-WAY', 'service_type' => 'SEA', 'status' => 'SENT']);
        $child = Consolidation::create(['code' => 'CNT-WAY-E1', 'service_type' => 'SEA', 'status' => 'SENT', 'parent_id' => $sea->id]);
        ConsolidationItem::create(['consolidation_id' => $sea->id, 'preregistration_id' => $this->package('P2', 'IN_TRANSIT')->id, 'scanned_at' => now()]);
        ConsolidationItem::create(['consolidation_id' => $child->id, 'preregistration_id' => $this->package('P3', 'IN_TRANSIT')->id]);

        $this->actingAs($this->user)->get(route('consolidations.index', ['status' => 'RECEIVED']))
            ->assertOk()
            ->assertSee('SAC-DONE')
            ->assertDontSee('CNT-WAY');

        $this->actingAs($this->user)->get(route('consolidations.index', ['status' => 'SENT']))
            ->assertOk()
            ->assertSee('CNT-WAY')
            ->assertDontSee('SAC-DONE');
    }
}
