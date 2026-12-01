<?php

namespace Tests\Feature;

use App\Models\Consolidation;
use App\Models\ConsolidationItem;
use App\Models\Preregistration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NicAttachExistingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Consolidation $sentSack;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['agency_id' => null, 'permissions' => ['module.nic']]);
        $this->sentSack = Consolidation::create(['code' => 'SAC-202608-0001', 'service_type' => 'AIR', 'status' => 'SENT', 'sent_at' => now()]);
    }

    private function package(string $warehouse, string $status = 'RECEIVED_MIAMI', string $service = 'AIR'): Preregistration
    {
        return Preregistration::create([
            'intake_type' => 'COURIER',
            'tracking_external' => '1ZATTACH'.$warehouse,
            'warehouse_code' => $warehouse,
            'label_name' => 'CLIENTE '.$warehouse,
            'service_type' => $service,
            'intake_weight_lbs' => 3,
            'status' => $status,
        ]);
    }

    private function scan(string $code)
    {
        return $this->actingAs($this->user)
            ->postJson(route('nic-consolidations.scan', $this->sentSack->id), ['code' => $code]);
    }

    public function test_package_without_sack_gets_attach_offer_and_is_received(): void
    {
        $package = $this->package('890002');

        $offer = $this->scan('890002')
            ->assertStatus(422)
            ->assertJsonPath('attach.preregistration_id', $package->id)
            ->json('attach');

        $this->actingAs($this->user)
            ->post($offer['url'], ['preregistration_id' => $offer['preregistration_id']])
            ->assertRedirect(route('nic-consolidations.show', $this->sentSack->id))
            ->assertSessionHas('success');

        $package->refresh();
        $this->assertSame('IN_WAREHOUSE_NIC', $package->status);
        $this->assertNotNull($package->received_nic_at);
        $item = $package->consolidationItem;
        $this->assertSame($this->sentSack->id, $item->consolidation_id);
        $this->assertNotNull($item->scanned_at);

        $this->actingAs($this->user)->get(route('nic-consolidations.show', $this->sentSack->id))
            ->assertOk()
            ->assertSee('890002');
    }

    public function test_package_in_unsent_miami_sack_is_moved_here(): void
    {
        $openSack = Consolidation::create(['code' => 'SAC-202608-0002', 'service_type' => 'AIR', 'status' => 'OPEN']);
        $package = $this->package('890003');
        $item = ConsolidationItem::create(['consolidation_id' => $openSack->id, 'preregistration_id' => $package->id]);

        $this->scan('890003')->assertStatus(422)->assertJsonPath('attach.preregistration_id', $package->id);

        $this->actingAs($this->user)
            ->post(route('nic-consolidations.attach-existing', $this->sentSack->id), ['preregistration_id' => $package->id])
            ->assertSessionHas('success');

        $this->assertSame($this->sentSack->id, $item->fresh()->consolidation_id);
        $this->assertSame(0, $openSack->items()->count());
        $this->assertSame('IN_WAREHOUSE_NIC', $package->fresh()->status);
    }

    public function test_no_offer_when_package_belongs_to_another_sent_sack(): void
    {
        $otherSent = Consolidation::create(['code' => 'SAC-202608-0003', 'service_type' => 'AIR', 'status' => 'SENT']);
        $package = $this->package('890004', 'IN_TRANSIT');
        ConsolidationItem::create(['consolidation_id' => $otherSent->id, 'preregistration_id' => $package->id]);

        $this->scan('890004')
            ->assertStatus(422)
            ->assertJsonPath('attach', null)
            ->assertJsonPath('message', 'El paquete pertenece al saco SAC-202608-0003, no a este.');

        $this->actingAs($this->user)
            ->post(route('nic-consolidations.attach-existing', $this->sentSack->id), ['preregistration_id' => $package->id])
            ->assertSessionHas('error');
        $this->assertSame($otherSent->id, $package->fresh()->consolidationItem->consolidation_id);
    }

    public function test_no_offer_for_pending_or_wrong_service_package(): void
    {
        $this->package('890005', 'PHOTO_PENDING');
        $this->package('890006', 'RECEIVED_MIAMI', 'SEA');

        $this->scan('890005')->assertStatus(422)->assertJsonPath('attach', null);
        $this->scan('890006')->assertStatus(422)->assertJsonPath('attach', null);
    }

    public function test_unknown_code_still_offers_registration(): void
    {
        $this->scan('1ZNOEXISTE999')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Código no encontrado.')
            ->assertJsonStructure(['register_url']);
    }
}
