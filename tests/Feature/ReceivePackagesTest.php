<?php

namespace Tests\Feature;

use App\Models\Consolidation;
use App\Models\Preregistration;
use App\Models\User;
use App\Services\ConsolidationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReceivePackagesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->user = User::factory()->create(['agency_id' => null]);
    }

    private function service(): ConsolidationService
    {
        return app(ConsolidationService::class);
    }

    private function openAirSack(): Consolidation
    {
        $sack = Consolidation::create(['code' => 'SAC-202611-0001', 'service_type' => 'AIR', 'status' => 'OPEN']);
        $this->service()->markReceiving($sack);

        return $sack->fresh();
    }

    /**
     * @return array{0: Consolidation, 1: Consolidation}
     */
    private function openContainerWithEContainer(): array
    {
        $container = Consolidation::create(['code' => 'CNT-202611-0001', 'service_type' => 'SEA', 'status' => 'OPEN']);
        $this->service()->markReceiving($container);
        $eContainer = $this->service()->createChild($container->fresh(), Consolidation::KIND_E_CONTAINER);

        return [$container->fresh(), $eContainer->fresh()];
    }

    private function receive(array $overrides = [])
    {
        return $this->actingAs($this->user)->postJson(route('receive.store'), array_merge([
            'service_type' => 'AIR',
            'receive_type' => Preregistration::RECEIVE_PAQUETERIA,
            'tracking_external' => '1ZRECEIVE0001',
            'photo' => UploadedFile::fake()->image('paquete.jpg', 400, 400),
        ], $overrides));
    }

    public function test_pages_render_with_destinations(): void
    {
        $this->openAirSack();

        $this->actingAs($this->user)->get(route('receive.index'))
            ->assertOk()
            ->assertSee('Hoy:')
            ->assertSee('SAC-202611-0001')
            ->assertSee('No hay contenedor marítimo abierto');

        $this->actingAs($this->user)->get(route('receive.scan', ['service' => 'SEA']))
            ->assertOk()
            ->assertSee('Guardar y siguiente')
            ->assertSee('Últimos 5')
            ->assertSee('Tracking leído')
            ->assertSee('No es este · escanear otra vez')
            ->assertDontSee('skylinkReadTrackingFromFile', false);
    }

    public function test_air_package_goes_to_receiving_air_sack(): void
    {
        $sack = $this->openAirSack();

        $this->receive()
            ->assertOk()
            ->assertJsonPath('target.type', ConsolidationService::TARGET_AIR_SACK)
            ->assertJsonPath('today_count', 1)
            ->assertJsonCount(1, 'recent');

        $package = Preregistration::where('tracking_external', '1ZRECEIVE0001')->firstOrFail();
        $this->assertSame('PHOTO_PENDING', $package->status);
        $this->assertSame('AIR', $package->service_type);
        $this->assertSame('COURIER', $package->intake_type);
        $this->assertSame(Preregistration::RECEIVE_PAQUETERIA, $package->receive_type);
        $this->assertNull($package->agency_id);
        $this->assertNotNull($package->warehouse_code);
        $this->assertSame($sack->id, $package->consolidationItem->consolidation_id);
        $this->assertSame(1, $package->photos()->count());
    }

    public function test_air_without_open_sack_is_rejected_and_not_saved(): void
    {
        $this->receive()
            ->assertStatus(422)
            ->assertJsonPath('no_destination', true);

        $this->assertSame(0, Preregistration::count());
        $this->assertSame(0, Consolidation::count());
    }

    public function test_sea_paqueteria_goes_to_open_e_container(): void
    {
        [, $eContainer] = $this->openContainerWithEContainer();

        $this->receive(['service_type' => 'SEA', 'intake_weight_lbs' => '1.25'])
            ->assertOk()
            ->assertJsonPath('target.type', ConsolidationService::TARGET_E_CONTAINER)
            ->assertJsonPath('target.label', 'E-Container #1');

        $package = Preregistration::where('tracking_external', '1ZRECEIVE0001')->firstOrFail();
        $this->assertSame('SEA', $package->service_type);
        $this->assertSame($eContainer->id, $package->consolidationItem->consolidation_id);
    }

    public function test_caja_courier_is_no_longer_a_receive_type(): void
    {
        $this->openAirSack();
        $this->openContainerWithEContainer();

        foreach (['AIR', 'SEA'] as $service) {
            $this->receive([
                'service_type' => $service,
                'receive_type' => Preregistration::RECEIVE_CAJA_COURIER,
                'intake_weight_lbs' => '10',
            ])->assertStatus(422)->assertJsonValidationErrors('receive_type');
        }

        $this->assertSame(0, Preregistration::count());
    }

    public function test_sea_paqueteria_without_e_container_is_rejected(): void
    {
        $container = Consolidation::create(['code' => 'CNT-202611-0001', 'service_type' => 'SEA', 'status' => 'OPEN']);
        $this->service()->markReceiving($container);

        $this->receive(['service_type' => 'SEA', 'intake_weight_lbs' => '2'])
            ->assertStatus(422)
            ->assertJsonPath('no_destination', true);

        $this->assertSame(0, Preregistration::count());
        $this->assertSame(0, $container->children()->count());
    }

    public function test_e_container_can_be_opened_from_receive_screen(): void
    {
        $container = Consolidation::create(['code' => 'CNT-202611-0001', 'service_type' => 'SEA', 'status' => 'OPEN']);
        $this->service()->markReceiving($container);

        $this->actingAs($this->user)->postJson(route('receive.e-container'))
            ->assertOk()
            ->assertJsonPath('destinations.SEA.child_open', true);

        $eContainer = $container->children()->firstOrFail();
        $this->assertSame(Consolidation::KIND_E_CONTAINER, $eContainer->kind);
        $this->assertTrue($eContainer->is_receiving);

        // Pulsar otra vez no crea otro: ya hay uno abierto.
        $this->actingAs($this->user)->postJson(route('receive.e-container'))->assertOk();
        $this->assertSame(1, $container->children()->count());

        $this->receive(['service_type' => 'SEA', 'intake_weight_lbs' => '2'])
            ->assertOk()
            ->assertJsonPath('target.type', ConsolidationService::TARGET_E_CONTAINER);
        $this->assertSame(1, $eContainer->items()->count());
    }

    public function test_e_container_cannot_be_opened_without_open_container(): void
    {
        $this->actingAs($this->user)->postJson(route('receive.e-container'))
            ->assertStatus(422);

        $this->assertSame(0, Consolidation::count());
    }

    public function test_sea_without_open_container_is_rejected(): void
    {
        $this->receive(['service_type' => 'SEA', 'intake_weight_lbs' => '2'])
            ->assertStatus(422)
            ->assertJsonPath('no_destination', true);

        $this->assertSame(0, Preregistration::count());
    }

    public function test_dropoff_is_cft_loose_and_dimension_is_optional(): void
    {
        [$container] = $this->openContainerWithEContainer();

        // Sin medidas: se guarda igual.
        $this->receive([
            'service_type' => 'SEA',
            'receive_type' => Preregistration::RECEIVE_DROPOFF,
            'tracking_external' => '',
            'intake_weight_lbs' => '30',
        ])->assertOk()->assertJsonPath('target.type', ConsolidationService::TARGET_LOOSE);

        $withoutDimension = Preregistration::where('receive_type', Preregistration::RECEIVE_DROPOFF)->firstOrFail();
        $this->assertNull($withoutDimension->dimension);
        $this->assertSame('CFT', $withoutDimension->service_type);
        $this->assertSame('DROP_OFF', $withoutDimension->intake_type);
        $this->assertSame($container->id, $withoutDimension->consolidationItem->consolidation_id);

        // Con medidas mal escritas: se pide corregirlas.
        $this->receive([
            'service_type' => 'SEA',
            'receive_type' => Preregistration::RECEIVE_DROPOFF,
            'tracking_external' => '',
            'intake_weight_lbs' => '30',
            'dimension' => 'grande',
        ])->assertStatus(422)->assertJsonValidationErrors('dimension');

        // Con medidas bien escritas: se guardan.
        $this->receive([
            'service_type' => 'SEA',
            'receive_type' => Preregistration::RECEIVE_DROPOFF,
            'tracking_external' => '',
            'intake_weight_lbs' => '30',
            'dimension' => '20x15x10',
        ])->assertOk()->assertJsonPath('target.type', ConsolidationService::TARGET_LOOSE);

        $this->assertSame('20X15X10', Preregistration::where('receive_type', Preregistration::RECEIVE_DROPOFF)->latest('id')->first()->dimension);
    }

    public function test_dropoff_is_not_allowed_for_air(): void
    {
        $this->openAirSack();

        $this->receive(['receive_type' => Preregistration::RECEIVE_DROPOFF, 'dimension' => '10x10x10'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('receive_type');
    }

    public function test_validation_rules(): void
    {
        $this->openAirSack();
        $this->openContainerWithEContainer();

        $this->receive(['service_type' => 'SEA'])->assertStatus(422)->assertJsonValidationErrors('intake_weight_lbs');
        $this->receive(['tracking_external' => ''])->assertStatus(422)->assertJsonValidationErrors('tracking_external');
        $this->receive(['photo' => null])->assertStatus(422)->assertJsonValidationErrors('photo');

        $this->receive()->assertOk();
        $this->receive()->assertStatus(422)->assertJsonValidationErrors('tracking_external');
    }

    public function test_check_tracking_reports_duplicates(): void
    {
        $this->openAirSack();
        $this->receive(['tracking_external' => '1ZDUPLICADO01'])->assertOk();
        $existing = Preregistration::where('tracking_external', '1ZDUPLICADO01')->firstOrFail();

        $this->actingAs($this->user)->getJson(route('receive.check', ['tracking' => ' 1zduplicado01 ']))
            ->assertOk()
            ->assertJson([
                'exists' => true,
                'tracking' => '1ZDUPLICADO01',
                'warehouse_code' => $existing->warehouse_code,
                'url' => route('preregistrations.show', $existing->id),
            ]);

        $this->actingAs($this->user)->getJson(route('receive.check', ['tracking' => 'FA-ZN-11-2026112703-144']))
            ->assertOk()
            ->assertJson(['exists' => false]);

        $this->actingAs($this->user)->getJson(route('receive.check'))
            ->assertOk()
            ->assertJson(['exists' => false]);

        $this->receive(['tracking_external' => '1ZDUPLICADO01'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tracking_external' => 'ya está registrado']);
    }

    public function test_scan_screen_has_clear_button_for_duplicates(): void
    {
        $this->actingAs($this->user)->get(route('receive.scan'))
            ->assertOk()
            ->assertSee('id="rcvClear"', false)
            ->assertSee('id="rcvClearCam"', false)
            ->assertSee(json_encode(route('receive.check')), false);
    }

    public function test_requires_preregistrations_permission(): void
    {
        $user = User::factory()->create(['agency_id' => null, 'permissions' => ['module.nic']]);

        $this->actingAs($user)->get(route('receive.index'))->assertRedirect();
        $this->actingAs($user)->get(route('receive.check', ['tracking' => '1ZNOPERM0001']))->assertRedirect();
        $this->openAirSack();
        $this->actingAs($user)->post(route('receive.store'), [
            'service_type' => 'AIR',
            'receive_type' => Preregistration::RECEIVE_PAQUETERIA,
            'tracking_external' => '1ZNOPERM0001',
            'photo' => UploadedFile::fake()->image('paquete.jpg', 400, 400),
        ])->assertRedirect();
        $this->assertSame(0, Preregistration::count());
    }
}
