<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Consolidation;
use App\Models\ConsolidationItem;
use App\Models\Prealert;
use App\Models\Preregistration;
use App\Services\ConsolidationService;
use App\Services\PreregistrationPhotoService;
use App\Services\WarehouseService;
use App\Support\ServiceType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReceiveController extends Controller
{
    /** Aéreo: solo Paquetería. Marítimo: Paquetería (E-container) o Dropoff (suelto en el contenedor). */
    public const RECEIVE_TYPES = [
        Preregistration::RECEIVE_PAQUETERIA,
        Preregistration::RECEIVE_DROPOFF,
    ];

    public function __construct(
        protected ConsolidationService $consolidationService,
        protected WarehouseService $warehouseService,
        protected PreregistrationPhotoService $photoService,
    ) {}

    public function index()
    {
        return view('receive.index', [
            'todayCount' => $this->todayCount(),
            'destinations' => $this->destinations(),
            'recent' => $this->recent(),
        ]);
    }

    public function scan(Request $request)
    {
        $service = strtoupper((string) $request->query('service', ''));

        return view('receive.scan', [
            'initialService' => in_array($service, ServiceType::ROUTES, true) ? $service : null,
            'todayCount' => $this->todayCount(),
            'destinations' => $this->destinations(),
            'recent' => $this->recent(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->merge([
            'service_type' => strtoupper((string) $request->input('service_type')),
            'receive_type' => strtoupper((string) $request->input('receive_type')),
            'tracking_external' => is_string($request->input('tracking_external'))
                ? Preregistration::normalizeTrackingExternal($request->input('tracking_external'))
                : null,
            'intake_weight_lbs' => filled($request->input('intake_weight_lbs')) ? $request->input('intake_weight_lbs') : null,
            'dimension' => filled($request->input('dimension')) ? trim((string) $request->input('dimension')) : null,
        ]);
        $isDropoff = $request->input('receive_type') === Preregistration::RECEIVE_DROPOFF;
        $isSea = $request->input('service_type') === ServiceType::SEA;

        $data = $request->validate([
            'service_type' => ['required', Rule::in(ServiceType::ROUTES)],
            'receive_type' => ['required', Rule::in(self::RECEIVE_TYPES)],
            'tracking_external' => [
                Rule::requiredIf(! $isDropoff),
                'nullable',
                'string',
                'max:255',
                Rule::unique('preregistrations', 'tracking_external')->whereNull('deleted_at'),
            ],
            'intake_weight_lbs' => [Rule::requiredIf($isSea), 'nullable', 'numeric', 'min:0.01', 'max:999999.99'],
            // Dropoff: las medidas son opcionales; si se escriben, deben venir bien.
            'dimension' => ['nullable', 'string', 'max:50'],
            'photo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ], [
            'service_type.*' => 'Seleccione Aéreo o Marítimo.',
            'receive_type.*' => 'Seleccione el tipo: Paquetería o Dropoff.',
            'tracking_external.required' => 'Escanee o escriba el tracking.',
            'tracking_external.unique' => 'Este tracking ya está registrado.',
            'intake_weight_lbs.required' => 'En marítimo el peso es obligatorio.',
            'intake_weight_lbs.numeric' => 'El peso debe ser un número.',
            'intake_weight_lbs.min' => 'El peso debe ser mayor a 0.',
            'photo.required' => 'Falta la foto del paquete.',
            'photo.*' => 'La foto no es válida.',
        ]);

        if ($isDropoff && ! $isSea) {
            throw ValidationException::withMessages(['receive_type' => 'Dropoff solo se recibe en marítimo.']);
        }
        if ($isDropoff && filled($data['dimension'] ?? null) && Preregistration::parseDimensionToInches($data['dimension']) === null) {
            throw ValidationException::withMessages(['dimension' => 'Escriba la dimensión como largo x ancho x alto, por ejemplo 20x15x10.']);
        }

        $serviceType = $isDropoff ? ServiceType::CFT : $data['service_type'];

        $result = $this->consolidationService->withReceivingLock(function () use ($data, $isDropoff, $serviceType) {
            $resolved = $this->consolidationService->resolveReceiveTarget($data['service_type'], $data['receive_type'], true);
            if ($resolved['error']) {
                return ['error' => $resolved['error']];
            }

            $preregistration = Preregistration::create([
                'intake_type' => $isDropoff ? 'DROP_OFF' : 'COURIER',
                'receive_type' => $data['receive_type'],
                'tracking_external' => $data['tracking_external'] ?? null,
                'warehouse_code' => $this->warehouseService->generateWarehouseCode(),
                'label_name' => '[PENDIENTE]',
                'service_type' => $serviceType,
                'intake_weight_lbs' => $data['intake_weight_lbs'] ?? null,
                'dimension' => $isDropoff ? ($data['dimension'] ?? null) : null,
                'status' => 'PHOTO_PENDING',
            ]);

            $target = $resolved['target'];
            $existing = $preregistration->consolidationItem()->with('consolidation')->first();
            if ($existing) {
                $target = $existing->consolidation;
            } else {
                ConsolidationItem::create([
                    'consolidation_id' => $target->id,
                    'preregistration_id' => $preregistration->id,
                ]);
            }

            return [
                'error' => null,
                'preregistration' => $preregistration,
                'target' => $target,
                'target_type' => $existing ? null : $resolved['type'],
            ];
        });

        if ($result['error']) {
            return response()->json([
                'message' => $result['error'],
                'no_destination' => true,
                'destinations' => $this->destinations(),
            ], 422);
        }

        /** @var Preregistration $preregistration */
        $preregistration = $result['preregistration'];
        $warning = null;
        try {
            $this->photoService->uploadPhoto($preregistration, $request->file('photo'));
        } catch (\Throwable $e) {
            report($e);
            $warning = 'El paquete se guardó pero la foto no subió. Agréguela desde Preregistros.';
        }

        $prealert = null;
        if (Schema::hasTable('prealerts')) {
            $prealert = Prealert::matchOpenByTracking($preregistration->tracking_external, $preregistration);
        }

        $target = $result['target'];
        $targetType = $result['target_type'] ?? $this->targetTypeFor($target);

        return response()->json([
            'message' => 'Guardado',
            'warning' => $warning,
            'package' => [
                'id' => $preregistration->id,
                'tracking' => $preregistration->tracking_external,
                'warehouse_code' => $preregistration->warehouse_code,
                'weight' => $preregistration->intake_weight_lbs !== null ? (float) $preregistration->intake_weight_lbs : null,
                'url' => route('preregistrations.show', $preregistration->id),
            ],
            'target' => [
                'type' => $targetType,
                'label' => $this->targetLabel($target),
            ],
            'prealert' => $prealert?->warehouseNotice(),
            'today_count' => $this->todayCount(),
            'destinations' => $this->destinations(),
            'recent' => $this->recent(),
        ]);
    }

    /**
     * ¿Este tracking ya está registrado? Se consulta apenas la cámara lo lee, para no seguir con un repetido.
     */
    public function checkTracking(Request $request): JsonResponse
    {
        $tracking = Preregistration::normalizeTrackingExternal((string) $request->query('tracking', ''));
        if ($tracking === null) {
            return response()->json(['exists' => false]);
        }

        $existing = Preregistration::query()
            ->where('tracking_external', $tracking)
            ->orderByDesc('id')
            ->first();

        if (! $existing) {
            return response()->json(['exists' => false, 'tracking' => $tracking]);
        }

        return response()->json([
            'exists' => true,
            'tracking' => $tracking,
            'warehouse_code' => $existing->warehouse_code,
            'when' => $existing->created_at?->copy()->setTimezone($this->displayTimezone())->format('d/m/Y g:i a'),
            'url' => route('preregistrations.show', $existing->id),
        ]);
    }

    /**
     * Abre (crea) a mano un E-container dentro del contenedor marítimo abierto, desde la pantalla de recibir.
     */
    public function openEContainer(): JsonResponse
    {
        $container = $this->consolidationService->receivingContainer();
        if (! $container) {
            return response()->json([
                'message' => 'No hay contenedor marítimo abierto.',
                'destinations' => $this->destinations(),
            ], 422);
        }

        $eContainer = $this->consolidationService->receivingEContainer($container);
        if (! $eContainer) {
            try {
                $eContainer = $this->consolidationService->createChild($container, Consolidation::KIND_E_CONTAINER);
            } catch (\RuntimeException $e) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'destinations' => $this->destinations(),
                ], 422);
            }
        }

        return response()->json([
            'message' => $eContainer->displayName().' abierto en '.$container->code.'.',
            'destinations' => $this->destinations(),
        ]);
    }

    private function todayCount(): int
    {
        $tz = $this->displayTimezone();
        $start = Carbon::now($tz)->startOfDay()->utc();

        return Preregistration::query()
            ->whereNotNull('receive_type')
            ->where('created_at', '>=', $start)
            ->count();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function destinations(): array
    {
        $airSack = $this->consolidationService->receivingAirSack();
        $container = $this->consolidationService->receivingContainer();
        $eContainer = $this->consolidationService->receivingEContainer($container);

        return [
            'AIR' => [
                'open' => (bool) $airSack,
                'label' => $airSack ? $this->targetLabel($airSack) : null,
                'count' => $airSack ? $airSack->items()->count() : 0,
                'url' => $airSack ? route('consolidations.show', $airSack->id) : route('consolidations.index', ['service_type' => ServiceType::AIR]),
                'empty' => 'No hay saco aéreo abierto',
            ],
            'SEA' => [
                'open' => (bool) $container,
                'label' => $container ? $this->targetLabel($container) : null,
                'child_label' => $eContainer ? $eContainer->displayName() : null,
                'child_open' => (bool) $eContainer,
                'count' => $eContainer ? $eContainer->items()->count() : 0,
                'container_count' => $container
                    ? ConsolidationItem::whereIn('consolidation_id', $this->consolidationService->familyIds($container))->count()
                    : 0,
                'url' => $container ? route('consolidations.show', $container->id) : route('consolidations.index', ['service_type' => ServiceType::SEA]),
                'empty' => 'No hay contenedor marítimo abierto',
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recent(): array
    {
        $tz = $this->displayTimezone();

        return Preregistration::query()
            ->whereNotNull('receive_type')
            ->with('consolidationItem.consolidation')
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(function (Preregistration $p) use ($tz) {
                $target = $p->consolidationItem?->consolidation;

                return [
                    'id' => $p->id,
                    'tracking' => $p->tracking_external ?: $p->warehouse_code,
                    'weight' => $p->intake_weight_lbs !== null ? (float) $p->intake_weight_lbs : null,
                    'target_type' => $target ? $this->targetTypeFor($target) : null,
                    'target_label' => $target ? $this->targetLabel($target) : 'Sin destino',
                    'time' => $p->created_at?->copy()->setTimezone($tz)->format('g:i a'),
                    'url' => route('preregistrations.show', $p->id),
                ];
            })
            ->all();
    }

    private function targetTypeFor(?Consolidation $target): ?string
    {
        if (! $target) {
            return null;
        }
        if ($target->isEContainer()) {
            return ConsolidationService::TARGET_E_CONTAINER;
        }
        if ($target->isContainer()) {
            return ConsolidationService::TARGET_LOOSE;
        }

        return ConsolidationService::TARGET_AIR_SACK;
    }

    private function targetLabel(?Consolidation $target): string
    {
        if (! $target) {
            return 'Sin destino';
        }
        if ($target->isChild()) {
            return $target->displayName();
        }

        return $target->unitNounTitle().' '.$target->code;
    }

    private function displayTimezone(): string
    {
        return config('app.display_timezone') ?: 'America/New_York';
    }
}
