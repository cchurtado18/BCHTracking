<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Preregistration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class QuickCourierCameraScanTest extends TestCase
{
    use RefreshDatabase;

    public function test_quick_courier_page_opens_native_camera_only(): void
    {
        $user = User::factory()->create(['agency_id' => null]);

        $this->actingAs($user)
            ->get(route('preregistrations.quick-courier'))
            ->assertOk()
            ->assertDontSee('id="cspOverlay"', false)
            ->assertDontSee('skylinkOpenScanPhotoCamera', false)
            ->assertSee('Tomar foto')
            ->assertSee('Detener cámara')
            ->assertSee('Tome la foto del paquete y, si quiere, el tracking')
            ->assertSee('id="quickTakePhoto"', false)
            ->assertSee('Peso (lb)')
            ->assertSee('id="intake_weight_lbs"', false)
            ->assertSee('Opcional en aéreo', false)
            ->assertSee('Servicio')
            ->assertSee('id="service_type"', false)
            ->assertSee('value="AIR" selected', false)
            ->assertSee('Aéreo')
            ->assertSee('Marítimo');

        $this->assertSaveNextButtons($user, 'preregistrations.quick-courier');

        $html = $this->actingAs($user)->get(route('preregistrations.quick-courier'))->getContent();
        $this->assertMatchesRegularExpression(
            '/skylinkApplyPreregService = function[\s\S]*dispatchEvent\(new Event\(\'change\'\)\);\s*\};\s*document\.addEventListener\(/',
            $html
        );
    }

    public function test_tracking_photo_page_includes_scan_then_photo_camera(): void
    {
        $user = User::factory()->create(['agency_id' => null]);

        $this->actingAs($user)
            ->get(route('preregistrations.tracking-photo'))
            ->assertOk()
            ->assertSee('id="cspOverlay"', false)
            ->assertSee('data-csp-build="27"', false)
            ->assertSee('startScanLoop', false)
            ->assertSee('drawGuideBand', false)
            ->assertSee('drawQrBox', false)
            ->assertSee('extractFromUrl', false)
            ->assertSee('isUpsTracking', false)
            ->assertSee('isAmazonTracking', false)
            ->assertSee('padQuietZone', false)
            ->assertSee('coverMappedCrop', false)
            ->assertSee('F.QR_CODE, F.CODE_128, F.DATA_MATRIX', false)
            ->assertSee('alnumOnly', false)
            ->assertSee('canonicalTracking', false)
            ->assertSee('trackingFromRaw', false)
            ->assertSee('stripRoutingPrefix', false)
            ->assertSee('Abrir cámara')
            ->assertDontSee('Fotografiar el código')
            ->assertSee('/vendor/html5-qrcode.min.js')
            ->assertSee('html5-qrcode.min.js')
            ->assertSee('skylinkOpenScanPhotoCamera', false)
            ->assertSee('id="cspZoomIn"', false)
            ->assertSee('id="cspZoomOut"', false)
            ->assertSee('applyPhotoZoom', false)
            ->assertSee('Usar este tracking')
            ->assertSee('No es este — seguir buscando')
            ->assertSee('Tomar foto del paquete')
            ->assertSee('Apunte el código de barras o el QR del tracking')
            ->assertSee('Tracking (se llena al escanear)')
            ->assertSee('id="quickTakePhoto"', false)
            ->assertSee('Si el tracking está vacío')
            ->assertSee('Peso (lb)')
            ->assertSee('id="intake_weight_lbs"', false)
            ->assertSee('Opcional en aéreo', false)
            ->assertSee('Servicio')
            ->assertSee('id="service_type"', false)
            ->assertSee('value="AIR" selected', false)
            ->assertSee('Aéreo')
            ->assertSee('Marítimo');

        $this->assertSaveNextButtons($user, 'preregistrations.tracking-photo');
    }

    private function assertSaveNextButtons(User $user, string $routeName): void
    {
        $this->actingAs($user)
            ->get(route($routeName))
            ->assertOk()
            ->assertSee('id="quickSaveNext"', false)
            ->assertSee('Guardar y siguiente')
            ->assertSee('id="quickFinish"', false)
            ->assertSee('Terminar')
            ->assertSee(e(route('preregistrations.index', ['clear_filters' => 1])), false)
            ->assertSee('clearForm', false)
            ->assertSee('todavía se está guardando un paquete', false)
            ->assertSee('Hay un paquete sin guardar', false)
            ->assertDontSee('Guardar preregistro rápido');
    }

    public function test_quick_courier_air_weight_is_optional_and_sea_weight_is_required(): void
    {
        Storage::fake('public');
        $user = User::factory()->create(['agency_id' => null]);
        $photo = UploadedFile::fake()->image('caja.jpg', 400, 400);

        $this->actingAs($user)
            ->post(route('preregistrations.store-quick-courier'), [
                'tracking_external' => '1ZWEIGHTAIR001',
                'service_type' => 'AIR',
                'photos' => [$photo],
            ])
            ->assertRedirect();

        $air = Preregistration::where('tracking_external', '1ZWEIGHTAIR001')->first();
        $this->assertNotNull($air);
        $this->assertNull($air->intake_weight_lbs);
        $this->assertSame('AIR', $air->service_type);
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $air->warehouse_code);

        $this->actingAs($user)
            ->post(route('preregistrations.store-quick-courier'), [
                'tracking_external' => '1ZWEIGHTSEA001',
                'service_type' => 'SEA',
                'photos' => [$photo],
            ])
            ->assertSessionHasErrors('intake_weight_lbs');

        $this->actingAs($user)
            ->post(route('preregistrations.store-quick-courier'), [
                'tracking_external' => '1ZWEIGHTSEA001',
                'service_type' => 'SEA',
                'intake_weight_lbs' => 12.75,
                'photos' => [$photo],
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('preregistrations', [
            'tracking_external' => '1ZWEIGHTSEA001',
            'intake_weight_lbs' => 12.75,
            'service_type' => 'SEA',
            'status' => 'PHOTO_PENDING',
        ]);
    }

    public function test_quick_courier_store_defaults_to_air_and_can_save_sea(): void
    {
        Storage::fake('public');
        $user = User::factory()->create(['agency_id' => null]);
        $photo = UploadedFile::fake()->image('caja.jpg', 400, 400);

        $this->actingAs($user)
            ->post(route('preregistrations.store-quick-courier'), [
                'tracking_external' => '1ZSERVICETEST001',
                'intake_weight_lbs' => 4.5,
                'photos' => [$photo],
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('preregistrations', [
            'tracking_external' => '1ZSERVICETEST001',
            'service_type' => 'AIR',
            'status' => 'PHOTO_PENDING',
        ]);

        $this->actingAs($user)
            ->post(route('preregistrations.store-quick-courier'), [
                'tracking_external' => '1ZSERVICETEST002',
                'service_type' => 'CFT',
                'intake_weight_lbs' => 4.5,
                'photos' => [$photo],
            ])
            ->assertSessionHasErrors('service_type');

        $seaResponse = $this->actingAs($user)
            ->post(route('preregistrations.store-quick-courier'), [
                'tracking_external' => '1ZSERVICETEST002',
                'service_type' => 'SEA',
                'intake_weight_lbs' => 4.5,
                'photos' => [$photo],
            ]);

        $this->assertDatabaseHas('preregistrations', [
            'tracking_external' => '1ZSERVICETEST002',
            'service_type' => 'SEA',
            'intake_weight_lbs' => 4.5,
            'status' => 'PHOTO_PENDING',
        ]);
        $sea = Preregistration::where('tracking_external', '1ZSERVICETEST002')->first();
        $this->assertNotNull($sea);
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $sea->warehouse_code);
        $seaResponse->assertRedirect(route('preregistrations.show', $sea->id));
    }

    public function test_quick_courier_and_tracking_photo_pages_offer_tbc(): void
    {
        $user = User::factory()->create(['agency_id' => null]);

        $this->actingAs($user)
            ->get(route('preregistrations.quick-courier'))
            ->assertOk()
            ->assertSee('TBC — Por confirmar')
            ->assertSee('value="TBC"', false);

        $this->actingAs($user)
            ->get(route('preregistrations.tracking-photo'))
            ->assertOk()
            ->assertSee('TBC — Por confirmar')
            ->assertSee('value="TBC"', false);
    }

    public function test_preregistration_index_links_to_receive_packages_instead_of_quick_captures(): void
    {
        $user = User::factory()->create(['agency_id' => null]);

        $this->actingAs($user)
            ->get(route('preregistrations.index'))
            ->assertOk()
            ->assertSee(route('receive.index'))
            ->assertDontSee('Captura rápida Courier')
            ->assertDontSee('Captura tracking + foto');

        $this->actingAs($user)->get(route('preregistrations.quick-courier'))->assertOk();
    }

    public function test_agency_user_cannot_open_quick_courier_or_tracking_photo(): void
    {
        $agency = Agency::create([
            'name' => 'Subagencia Camara',
            'code' => 'CAM1',
            'is_active' => true,
            'is_main' => false,
        ]);
        $user = User::factory()->create(['agency_id' => $agency->id]);

        $this->actingAs($user)
            ->get(route('preregistrations.quick-courier'))
            ->assertRedirect(route('packages.index'));

        $this->actingAs($user)
            ->get(route('preregistrations.tracking-photo'))
            ->assertRedirect(route('packages.index'));
    }
}
