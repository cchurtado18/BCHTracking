<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Consolidation;
use App\Models\ConsolidationItem;
use App\Models\Preregistration;
use App\Models\User;
use App\Services\ConsolidationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReceivingVirtualsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['agency_id' => null, 'is_admin' => true]);
    }

    private function service(): ConsolidationService
    {
        return app(ConsolidationService::class);
    }

    private function container(string $code = 'CNT-202611-0001'): Consolidation
    {
        return Consolidation::create(['code' => $code, 'service_type' => 'SEA', 'status' => 'OPEN']);
    }

    private function package(string $tracking, string $warehouse, string $status = 'RECEIVED_MIAMI', string $service = 'SEA'): Preregistration
    {
        return Preregistration::create([
            'intake_type' => 'COURIER',
            'tracking_external' => $tracking,
            'warehouse_code' => $warehouse,
            'label_name' => 'CLIENTE '.$warehouse,
            'service_type' => $service,
            'intake_weight_lbs' => 2.5,
            'status' => $status,
        ]);
    }

    private function addItem(Consolidation $consolidation, Preregistration $package): ConsolidationItem
    {
        return ConsolidationItem::create(['consolidation_id' => $consolidation->id, 'preregistration_id' => $package->id]);
    }

    public function test_sea_consolidations_are_containers_and_air_are_sacks(): void
    {
        $this->assertSame(Consolidation::KIND_CONTAINER, $this->container()->kind);
        $sack = Consolidation::create(['code' => 'SAC-202611-0001', 'service_type' => 'AIR', 'status' => 'OPEN']);
        $this->assertSame(Consolidation::KIND_SACK, $sack->kind);
        $this->assertStringStartsWith('ECN-', $this->service()->generateCode('SEA', Consolidation::KIND_E_CONTAINER));
    }

    public function test_marking_receiving_unmarks_previous_of_same_kind(): void
    {
        $first = $this->container('CNT-202611-0001');
        $second = $this->container('CNT-202611-0002');
        $airSack = Consolidation::create(['code' => 'SAC-202611-0001', 'service_type' => 'AIR', 'status' => 'OPEN']);
        $this->service()->markReceiving($airSack);

        $this->actingAs($this->admin)->post(route('consolidations.receiving', $first->id))->assertRedirect();
        $this->actingAs($this->admin)->post(route('consolidations.receiving', $second->id))->assertRedirect();

        $this->assertFalse($first->fresh()->is_receiving);
        $this->assertTrue($second->fresh()->is_receiving);
        $this->assertTrue($airSack->fresh()->is_receiving);
    }

    public function test_first_e_container_receives_and_no_sacks_inside_container(): void
    {
        $container = $this->container();

        $this->actingAs($this->admin)
            ->post(route('consolidations.children.store', $container->id), ['kind' => Consolidation::KIND_E_CONTAINER])
            ->assertRedirect();
        $this->actingAs($this->admin)
            ->post(route('consolidations.children.store', $container->id), ['kind' => Consolidation::KIND_E_CONTAINER])
            ->assertRedirect();
        $this->actingAs($this->admin)
            ->post(route('consolidations.children.store', $container->id), ['kind' => Consolidation::KIND_SACK])
            ->assertSessionHasErrors('kind');

        $children = $container->children()->get();
        $this->assertCount(2, $children);
        $this->assertSame([true, false], $children->pluck('is_receiving')->all());
        $this->assertSame('E-Container #2', $children[1]->displayName());

        $this->expectException(\RuntimeException::class);
        $this->service()->createChild($container->fresh(), Consolidation::KIND_SACK);
    }

    public function test_closing_e_container_opens_the_next_one_in_same_container(): void
    {
        $container = $this->container();
        $first = $this->service()->createChild($container, Consolidation::KIND_E_CONTAINER);

        $this->actingAs($this->admin)
            ->post(route('consolidations.close-next', $first->id))
            ->assertRedirect();

        $this->assertSame('CLOSED', $first->fresh()->status);
        $next = $this->service()->receivingEContainer($container);
        $this->assertNotNull($next);
        $this->assertSame($container->id, $next->parent_id);
        $this->assertSame('E-Container #2', $next->displayName());
    }

    public function test_container_has_no_close_and_open_next(): void
    {
        $container = $this->container();
        $this->service()->createChild($container, Consolidation::KIND_E_CONTAINER);

        $this->actingAs($this->admin)->get(route('consolidations.show', $container->id))
            ->assertOk()
            ->assertDontSee('Cerrar y abrir siguiente')
            ->assertDontSee('+ Saco');

        $this->actingAs($this->admin)
            ->post(route('consolidations.close-next', $container->id))
            ->assertSessionHas('error');
        $this->assertSame('OPEN', $container->fresh()->status);
        $this->assertSame(1, Consolidation::where('kind', Consolidation::KIND_CONTAINER)->count());
    }

    public function test_sending_container_sends_children_and_their_packages(): void
    {
        $container = $this->container();
        $eContainer = $this->service()->createChild($container, Consolidation::KIND_E_CONTAINER);
        $loose = $this->package('1ZLOOSE0001', '100001');
        $inside = $this->package('1ZINSIDE0001', '100002');
        $this->addItem($container, $loose);
        $this->addItem($eContainer, $inside);

        $this->actingAs($this->admin)
            ->post(route('consolidations.send', $container->id))
            ->assertRedirect()
            ->assertSessionMissing('error');

        $this->assertSame('SENT', $container->fresh()->status);
        $this->assertSame('SENT', $eContainer->fresh()->status);
        $this->assertSame('IN_TRANSIT', $loose->fresh()->status);
        $this->assertSame('IN_TRANSIT', $inside->fresh()->status);
    }

    public function test_child_cannot_be_sent_alone_and_container_with_children_cannot_be_deleted(): void
    {
        $container = $this->container();
        $eContainer = $this->service()->createChild($container, Consolidation::KIND_E_CONTAINER);
        $this->addItem($eContainer, $this->package('1ZCHILD0001', '100003'));

        $this->actingAs($this->admin)->post(route('consolidations.send', $eContainer->id))->assertRedirect();
        $this->assertSame('OPEN', $eContainer->fresh()->status);

        $this->actingAs($this->admin)->delete(route('consolidations.destroy', $container->id))->assertRedirect();
        $this->assertNotNull(Consolidation::find($container->id));
    }

    public function test_move_package_from_loose_or_sibling_into_child(): void
    {
        $container = $this->container();
        $first = $this->service()->createChild($container, Consolidation::KIND_E_CONTAINER);
        $second = $this->service()->createChild($container, Consolidation::KIND_E_CONTAINER);
        $package = $this->package('1ZMOVE00001', '100004');
        $item = $this->addItem($container, $package);

        $this->actingAs($this->admin)
            ->postJson(route('consolidations.move-item', $second->id), ['code' => '100004'])
            ->assertOk();
        $this->assertSame($second->id, $item->fresh()->consolidation_id);

        $this->actingAs($this->admin)
            ->postJson(route('consolidations.move-item', $first->id), ['code' => '1ZMOVE00001'])
            ->assertOk();
        $this->assertSame($first->id, $item->fresh()->consolidation_id);

        $this->actingAs($this->admin)
            ->postJson(route('consolidations.move-item', $first->id), ['code' => '1ZMOVE00001'])
            ->assertStatus(422);

        $other = $this->package('1ZOTHER0001', '100005');
        $this->actingAs($this->admin)
            ->postJson(route('consolidations.move-item', $first->id), ['code' => '1ZOTHER0001'])
            ->assertStatus(422);
        $this->assertNull($other->fresh()->consolidationItem);
    }

    public function test_container_page_shows_loose_and_children_totals(): void
    {
        $container = $this->container();
        $eContainer = $this->service()->createChild($container, Consolidation::KIND_E_CONTAINER);
        $this->addItem($container, $this->package('1ZPAGE00001', '100006'));
        $this->addItem($eContainer, $this->package('1ZPAGE00002', '100007'));

        $this->actingAs($this->admin)->get(route('consolidations.show', $container->id))
            ->assertOk()
            ->assertSee('E-containers')
            ->assertSee('Bultos sueltos')
            ->assertSee('E-Container #1')
            ->assertSee('100006')
            ->assertSee('100007');

        $this->actingAs($this->admin)->get(route('consolidations.show', $eContainer->id))
            ->assertOk()
            ->assertSee('Mover un paquete aquí')
            ->assertSee('Volver al contenedor');

        $this->actingAs($this->admin)->get(route('consolidations.index'))
            ->assertOk()
            ->assertSee($container->code)
            ->assertDontSee($eContainer->code);
    }

    public function test_nic_sees_and_scans_packages_inside_children(): void
    {
        $container = $this->container();
        $eContainer = $this->service()->createChild($container, Consolidation::KIND_E_CONTAINER);
        $loose = $this->package('1ZNICLOOSE01', '100008');
        $inside = $this->package('1ZNICINSIDE1', '100009');
        $this->addItem($container, $loose);
        $this->addItem($eContainer, $inside);
        $this->service()->sendConsolidation($container->fresh());

        $this->actingAs($this->admin)->get(route('nic-consolidations.index'))
            ->assertOk()
            ->assertSee($container->code)
            ->assertDontSee($eContainer->code);

        $this->actingAs($this->admin)->get(route('nic-consolidations.index', ['saco_code' => $eContainer->code]))
            ->assertRedirect(route('nic-consolidations.show', $container->id));

        $this->actingAs($this->admin)->get(route('nic-consolidations.show', $container->id))
            ->assertOk()
            ->assertSee('100008')
            ->assertSee('100009');

        $this->actingAs($this->admin)
            ->postJson(route('nic-consolidations.scan', $container->id), ['code' => '100009'])
            ->assertOk()
            ->assertJsonPath('total_items', 2)
            ->assertJsonPath('scanned_count', 1);

        $this->assertSame('IN_WAREHOUSE_NIC', $inside->fresh()->status);
    }

    public function test_preregistrations_quick_filters(): void
    {
        $agency = Agency::create(['name' => 'Agencia', 'code' => 'AG01', 'phone' => '555', 'is_active' => true, 'is_main' => false]);
        $this->package('1ZFILTERAIR1', '100010', 'PHOTO_PENDING', 'AIR');
        $this->package('1ZFILTERCFT1', '100011', 'PHOTO_PENDING', 'CFT');
        $this->package('1ZFILTERSEA1', '100012', 'RECEIVED_MIAMI', 'SEA')->update(['agency_id' => $agency->id]);

        $this->actingAs($this->admin)->get(route('preregistrations.index', ['route' => 'SEA']))
            ->assertOk()
            ->assertSee('1ZFILTERCFT1')
            ->assertSee('1ZFILTERSEA1')
            ->assertDontSee('1ZFILTERAIR1');

        $this->actingAs($this->admin)->get(route('preregistrations.index', ['no_client' => 1]))
            ->assertOk()
            ->assertSee('1ZFILTERAIR1')
            ->assertSee('Sin cliente')
            ->assertDontSee('1ZFILTERSEA1');
    }

    public function test_empty_sack_and_container_can_be_opened_and_receive(): void
    {
        $this->actingAs($this->admin)
            ->post(route('consolidations.store-empty'), ['service_type' => 'AIR'])
            ->assertRedirect();
        $this->actingAs($this->admin)
            ->post(route('consolidations.store-empty'), ['service_type' => 'SEA'])
            ->assertRedirect();

        $sack = Consolidation::where('service_type', 'AIR')->firstOrFail();
        $container = Consolidation::where('service_type', 'SEA')->firstOrFail();
        $this->assertSame(0, $sack->items()->count());
        $this->assertSame(Consolidation::KIND_SACK, $sack->kind);
        $this->assertSame(Consolidation::KIND_CONTAINER, $container->kind);
        $this->assertTrue($sack->is_receiving);
        $this->assertTrue($container->is_receiving);
        $this->assertSame($sack->id, $this->service()->receivingAirSack()?->id);
        $this->assertSame($container->id, $this->service()->receivingContainer()?->id);
    }

    public function test_only_one_open_sack_and_one_open_container_at_a_time(): void
    {
        $this->actingAs($this->admin)->post(route('consolidations.store-empty'), ['service_type' => 'AIR']);
        $this->actingAs($this->admin)->post(route('consolidations.store-empty'), ['service_type' => 'SEA']);

        $this->actingAs($this->admin)
            ->post(route('consolidations.store-empty'), ['service_type' => 'AIR'])
            ->assertSessionHas('error');
        $this->actingAs($this->admin)
            ->post(route('consolidations.store'), ['service_type' => 'SEA'])
            ->assertSessionHas('error');
        $this->actingAs($this->admin)
            ->post(route('consolidations.store-scan'), ['service_type' => 'AIR', 'entry_codes' => ['1ZONEOPEN01']])
            ->assertSessionHas('error');

        $this->assertSame(1, Consolidation::where('service_type', 'AIR')->count());
        $this->assertSame(1, Consolidation::where('service_type', 'SEA')->count());
    }

    public function test_closing_the_open_sack_allows_opening_a_new_one(): void
    {
        $this->actingAs($this->admin)->post(route('consolidations.store-empty'), ['service_type' => 'AIR']);
        $sack = Consolidation::firstOrFail();

        $this->actingAs($this->admin)
            ->post(route('consolidations.close-next', $sack->id))
            ->assertRedirect();

        $this->assertSame('CLOSED', $sack->fresh()->status);
        $this->assertSame(1, Consolidation::where('status', 'OPEN')->count());
        $this->assertTrue(Consolidation::where('status', 'OPEN')->firstOrFail()->is_receiving);
    }

    public function test_create_page_shows_open_sack_instead_of_button(): void
    {
        $this->actingAs($this->admin)->post(route('consolidations.store-empty'), ['service_type' => 'AIR']);
        $sack = Consolidation::firstOrFail();

        $this->actingAs($this->admin)->get(route('consolidations.create'))
            ->assertOk()
            ->assertSee('Abierto: '.$sack->code)
            ->assertSee('Abrir contenedor marítimo')
            ->assertDontSee('Abrir saco aéreo');
    }
}
