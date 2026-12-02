<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Consolidation;
use App\Models\ConsolidationItem;
use App\Models\Preregistration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NicReturnMissingTest extends TestCase
{
    use RefreshDatabase;

    private Consolidation $sack;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sack = Consolidation::create(['code' => 'SAC-202608-0001', 'service_type' => 'AIR', 'status' => 'SENT', 'sent_at' => now()]);
    }

    private function packageInSack(string $warehouse, bool $scanned = false): Preregistration
    {
        $package = Preregistration::create([
            'intake_type' => 'COURIER',
            'tracking_external' => '1ZRETURN'.$warehouse,
            'warehouse_code' => $warehouse,
            'label_name' => 'CLIENTE '.$warehouse,
            'service_type' => 'AIR',
            'intake_weight_lbs' => 2,
            'status' => $scanned ? 'IN_WAREHOUSE_NIC' : 'IN_TRANSIT',
        ]);
        ConsolidationItem::create([
            'consolidation_id' => $this->sack->id,
            'preregistration_id' => $package->id,
            'scanned_at' => $scanned ? now() : null,
        ]);

        return $package;
    }

    private function admin(): User
    {
        return User::factory()->create(['agency_id' => null, 'is_admin' => true]);
    }

    public function test_missing_list_has_search_by_tracking(): void
    {
        $this->packageInSack('890011');
        $this->packageInSack('000012', true);

        $this->actingAs($this->admin())->get(route('nic-consolidations.show', $this->sack->id))
            ->assertOk()
            ->assertSee('id="nic-missing-search"', false)
            ->assertSee('Buscar en faltantes por tracking, código o cliente')
            ->assertSee('data-search="1ZRETURN890011 890011 CLIENTE 890011"', false)
            ->assertSee('Tracking:')
            ->assertDontSee('data-search="1ZRETURN000012', false);
    }

    public function test_marked_missing_packages_go_back_to_miami_without_sack(): void
    {
        $first = $this->packageInSack('890001');
        $second = $this->packageInSack('000004');
        $arrived = $this->packageInSack('000005', true);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('nic-consolidations.show', $this->sack->id))
            ->assertOk()
            ->assertSee('No vino');

        $this->actingAs($admin)
            ->post(route('nic-consolidations.return-missing', $this->sack->id), [
                'preregistration_ids' => [$first->id, $second->id, $arrived->id],
                'return_reason' => 'No llegó en el saco SAC-202608-0001.',
            ])
            ->assertRedirect(route('nic-consolidations.show', $this->sack->id))
            ->assertSessionHas('success');

        foreach ([$first, $second] as $package) {
            $package->refresh();
            $this->assertSame('RECEIVED_MIAMI', $package->status);
            $this->assertNull($package->consolidationItem);
        }
        $this->assertSame('IN_WAREHOUSE_NIC', $arrived->fresh()->status);
        $this->assertSame(1, $this->sack->items()->count());
        $this->assertSame(2, AuditLog::where('action', 'admin_reset_to_miami')->count());

        $this->actingAs($admin)
            ->get(route('preregistrations.index', ['consolidation' => 'pending', 'search' => '890001']))
            ->assertOk()
            ->assertSee('890001');
    }

    public function test_single_button_uses_automatic_reason(): void
    {
        $package = $this->packageInSack('890001');

        $this->actingAs($this->admin())
            ->post(route('nic-consolidations.return-missing', $this->sack->id), ['preregistration_ids' => [$package->id]])
            ->assertSessionHas('success');

        $this->assertSame('RECEIVED_MIAMI', $package->fresh()->status);
        $this->assertStringContainsString(
            'No llegó en el saco SAC-202608-0001',
            AuditLog::where('action', 'admin_reset_to_miami')->value('summary')
        );
    }

    public function test_package_is_required(): void
    {
        $this->actingAs($this->admin())
            ->from(route('nic-consolidations.show', $this->sack->id))
            ->post(route('nic-consolidations.return-missing', $this->sack->id), [])
            ->assertSessionHasErrors('preregistration_ids');
    }

    public function test_user_without_reset_permission_cannot_return_or_see_option(): void
    {
        $package = $this->packageInSack('890001');
        $nicUser = User::factory()->create(['agency_id' => null, 'permissions' => ['module.nic']]);

        $this->actingAs($nicUser)->get(route('nic-consolidations.show', $this->sack->id))
            ->assertOk()
            ->assertDontSee('No vino');

        $this->actingAs($nicUser)
            ->post(route('nic-consolidations.return-missing', $this->sack->id), [
                'preregistration_ids' => [$package->id],
                'return_reason' => 'No llegó en el saco SAC-202608-0001.',
            ])
            ->assertRedirect();

        $this->assertSame('IN_TRANSIT', $package->fresh()->status);
    }

    public function test_user_with_reset_permission_can_return(): void
    {
        $package = $this->packageInSack('890001');
        $user = User::factory()->create(['agency_id' => null, 'permissions' => ['module.nic', 'action.reset_to_miami']]);

        $this->actingAs($user)
            ->post(route('nic-consolidations.return-missing', $this->sack->id), [
                'preregistration_ids' => [$package->id],
                'return_reason' => 'No llegó en el saco SAC-202608-0001.',
            ])
            ->assertSessionHas('success');

        $this->assertSame('RECEIVED_MIAMI', $package->fresh()->status);
    }
}
