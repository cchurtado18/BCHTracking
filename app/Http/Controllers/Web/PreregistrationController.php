<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\StorePreregistrationRequest;
use App\Models\Agency;
use App\Models\Consolidation;
use App\Models\ConsolidationItem;
use App\Models\Prealert;
use App\Models\Preregistration;
use App\Models\PreregistrationPhoto;
use App\Services\ClientPackageStatusMailer;
use App\Services\ConsolidationService;
use App\Services\PreregistrationPhotoService;
use App\Services\WarehouseService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class PreregistrationController extends Controller
{
    protected WarehouseService $warehouseService;

    protected PreregistrationPhotoService $photoService;

    protected ClientPackageStatusMailer $clientMailer;

    protected ConsolidationService $consolidationService;

    public function __construct(
        WarehouseService $warehouseService,
        PreregistrationPhotoService $photoService,
        ClientPackageStatusMailer $clientMailer,
        ConsolidationService $consolidationService,
    ) {
        $this->warehouseService = $warehouseService;
        $this->photoService = $photoService;
        $this->clientMailer = $clientMailer;
        $this->consolidationService = $consolidationService;
    }

    public function index(Request $request)
    {
        if ($request->has('clear_filters')) {
            session()->forget('preregistrations_index_filters');

            return redirect()->route('preregistrations.index');
        }

        $filterKeys = ['search', 'service_type', 'intake_type', 'status', 'agency_id', 'date_from', 'date_to', 'consolidation', 'no_client', 'route'];
        $stateKeys = array_merge($filterKeys, ['page']);
        if (! $request->hasAny($stateKeys) && session()->has('preregistrations_index_filters')) {
            return redirect()->route('preregistrations.index', session('preregistrations_index_filters'));
        }

        if ($request->hasAny($stateKeys)) {
            $state = $request->only($filterKeys);

            // Persist current pagination page so "Volver" can return to the same list page.
            if ($request->filled('page')) {
                $state['page'] = (int) $request->query('page');
            }

            session(['preregistrations_index_filters' => $state]);
        }

        $query = Preregistration::with(['photos', 'agency.parent', 'consolidationItem.consolidation']);

        if ($request->filled('service_type')) {
            $query->where('service_type', $request->service_type);
        }
        if ($request->filled('intake_type')) {
            $query->where('intake_type', $request->intake_type);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('agency_id') && (int) $request->agency_id > 0) {
            $query->where('agency_id', (int) $request->agency_id);
        }
        if ($request->boolean('no_client')) {
            $query->whereNull('agency_id');
        }
        $this->applyRouteFilter($query, $request->input('route'));
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('tracking_external', 'like', "%{$search}%")
                    ->orWhere('warehouse_code', 'like', "%{$search}%")
                    ->orWhere('label_name', 'like', "%{$search}%");
            });
        }
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
        $this->applyConsolidationFilter($query, $request->input('consolidation'));

        $preregistrations = $query->orderBy('created_at', 'desc')->paginate(15)->withQueryString();
        $preregistrations->getCollection()->each(function (Preregistration $package) {
            if ($package->status !== 'PHOTO_PENDING' && ! filled($package->warehouse_code)) {
                $this->warehouseService->ensureWarehouseCode($package);
            }
        });

        // Estadísticas con los mismos filtros
        $statsQuery = Preregistration::query();
        if ($request->filled('service_type')) {
            $statsQuery->where('service_type', $request->service_type);
        }
        if ($request->filled('intake_type')) {
            $statsQuery->where('intake_type', $request->intake_type);
        }
        if ($request->filled('status')) {
            $statsQuery->where('status', $request->status);
        }
        if ($request->filled('agency_id') && (int) $request->agency_id > 0) {
            $statsQuery->where('agency_id', (int) $request->agency_id);
        }
        if ($request->boolean('no_client')) {
            $statsQuery->whereNull('agency_id');
        }
        $this->applyRouteFilter($statsQuery, $request->input('route'));
        if ($request->filled('search')) {
            $search = $request->search;
            $statsQuery->where(function ($q) use ($search) {
                $q->where('tracking_external', 'like', "%{$search}%")
                    ->orWhere('warehouse_code', 'like', "%{$search}%")
                    ->orWhere('label_name', 'like', "%{$search}%");
            });
        }
        if ($request->filled('date_from')) {
            $statsQuery->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $statsQuery->whereDate('created_at', '<=', $request->date_to);
        }
        $this->applyConsolidationFilter($statsQuery, $request->input('consolidation'));
        $statsTotal = $statsQuery->count();
        $statsAir = (clone $statsQuery)->where('service_type', 'AIR')->count();
        $statsSea = (clone $statsQuery)->whereIn('service_type', ['SEA', 'CFT'])->count();
        $statsReceived = (clone $statsQuery)->where('status', 'RECEIVED_MIAMI')->count();
        $statsReady = (clone $statsQuery)->where('status', 'READY')->count();

        $agenciesForFilter = Agency::where('is_active', true)
            ->with('parent')
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'account_type', 'is_main', 'parent_agency_id']);

        return view('preregistrations.index', compact('preregistrations', 'statsTotal', 'statsAir', 'statsSea', 'statsReceived', 'statsReady', 'agenciesForFilter'));
    }

    public function create(Request $request)
    {
        if ($request->has('cancel_dropoff')) {
            session()->forget(['dropoff_warehouse_code', 'dropoff_bultos_total', 'dropoff_agency_id', 'dropoff_service_type', 'dropoff_tracking_external', 'dropoff_created_ids']);

            return redirect()->route('preregistrations.create');
        }

        $arrivedSack = null;
        if ($request->filled('arrived_consolidation_id')) {
            $arrivedSack = Consolidation::find((int) $request->input('arrived_consolidation_id'));
            if (! $arrivedSack || $arrivedSack->status !== 'SENT') {
                return redirect()->route('nic-consolidations.index')
                    ->with('error', 'Solo se pueden registrar paquetes llegados en un saco o contenedor ya enviado.');
            }
        }
        $arrivedTracking = $arrivedSack
            ? Preregistration::normalizeTrackingExternal((string) $request->input('tracking', ''))
            : null;

        $agencies = Agency::where('is_active', true)->orderBy('name')->get();
        $slo = $agencies->first(fn (Agency $a) => $a->isRootAccount());
        $sloClients = $slo
            ? $agencies->filter(fn (Agency $a) => $a->isDirectClient() && (int) $a->parent_agency_id === (int) $slo->id)->values()
            : collect();
        $partnerAgencies = $agencies->filter(fn (Agency $a) => ! $a->isDirectClient())->values();
        $partnerAgenciesJson = $partnerAgencies->map(fn (Agency $a) => [
            'id' => $a->id,
            'code' => $a->code,
            'name' => $a->name,
            'is_slo' => $a->isRootAccount(),
        ])->values();
        $sloClientsJson = $sloClients->map(fn (Agency $a) => [
            'id' => $a->id,
            'code' => $a->code,
            'name' => $a->name,
        ])->values();
        $dropoffContinuation = false;
        $dropoffStep = 1;
        $dropoffTotal = 1;
        $dropoffAgencyName = null;
        $dropoffServiceType = 'AIR';
        $dropoffWarehouseCode = null;

        $sessionWarehouse = session('dropoff_warehouse_code');
        if (! $arrivedSack && is_string($sessionWarehouse) && $sessionWarehouse !== '') {
            $anchor = Preregistration::query()
                ->where('intake_type', 'DROP_OFF')
                ->where('warehouse_code', $sessionWarehouse)
                ->orderBy('bulto_index')
                ->orderBy('id')
                ->first();
            if ($anchor && $this->hydrateDropoffSession($anchor)) {
                $dropoffContinuation = true;
                $dropoffStep = (int) $anchor->nextMissingDropoffIndex();
                $dropoffTotal = (int) $anchor->bultos_total;
                $dropoffWarehouseCode = $anchor->warehouse_code;
                $agencyId = session('dropoff_agency_id');
                if ($agencyId) {
                    $agency = Agency::find($agencyId);
                    $dropoffAgencyName = $agency ? $agency->name : null;
                }
                $dropoffServiceType = session('dropoff_service_type', 'AIR');
            }
        }

        return response()
            ->view('preregistrations.create', compact(
                'agencies',
                'partnerAgencies',
                'partnerAgenciesJson',
                'sloClients',
                'sloClientsJson',
                'slo',
                'dropoffContinuation',
                'dropoffStep',
                'dropoffTotal',
                'dropoffAgencyName',
                'dropoffServiceType',
                'dropoffWarehouseCode',
                'arrivedSack',
                'arrivedTracking'
            ))
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    public function continueDropoff(string $id)
    {
        $preregistration = Preregistration::findOrFail($id);
        if (! $this->hydrateDropoffSession($preregistration)) {
            return redirect()->route('preregistrations.show', $preregistration->id)
                ->with('error', 'Este Drop Off ya tiene todos los bultos o no se puede continuar.');
        }

        $next = $preregistration->nextMissingDropoffIndex();

        return redirect()->route('preregistrations.create')
            ->with('success', 'Continuando el Drop Off '.$preregistration->warehouse_code.': bulto '.$next.' de '.$preregistration->bultos_total.'.');
    }

    public function store(StorePreregistrationRequest $request)
    {
        $data = $request->validated();
        $data['intake_type'] = $data['intake_type'] ?? 'COURIER';
        $data['status'] = 'RECEIVED_MIAMI';

        if ($request->isArrivedInNic()) {
            return $this->storeArrivedInNic($request, $data);
        }

        // Drop off multi-bulto paso a paso: un bulto por vez, imprimir etiqueta y continuar
        if ($request->isDropoffStepSubmission()) {
            return $this->storeDropoffBultoStep($request, $data);
        }

        if ($request->isMultiBultoDropoff()) {
            return $this->storeMultiBultoDropoff($request, $data);
        }

        try {
            $data['warehouse_code'] = $this->warehouseService->generateWarehouseCode();
            $preregistration = Preregistration::create($data);
            $this->attachPrealertMatch($preregistration);
            $this->clientMailer->notifyReceivedInMiami($preregistration);
        } catch (\Throwable $e) {
            \Log::error('Preregistration store failed', ['exception' => $e->getMessage(), 'trace' => $e->getTraceAsString(), 'data' => $data]);

            return $this->storeError($request, 'No se pudo guardar el preregistro. '.$e->getMessage());
        }

        if ($request->hasFile('photo')) {
            try {
                $photo = $request->file('photo');
                if ($photo->getSize() > 10 * 1024 * 1024) {
                    return $this->storeRedirect(
                        $request,
                        route('preregistrations.show', $preregistration->id),
                        'Preregistro creado, pero la foto excede el tamaño máximo de 10MB.'
                    );
                }
                if (! in_array($photo->getMimeType(), ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'])) {
                    return $this->storeRedirect(
                        $request,
                        route('preregistrations.show', $preregistration->id),
                        'Preregistro creado, pero el formato de la foto no es válido.'
                    );
                }
                $this->photoService->uploadPhoto($preregistration, $photo);

                return $this->storeRedirect(
                    $request,
                    route('preregistrations.label', $preregistration->id),
                    'Preregistro creado con foto. Imprime la etiqueta para pegarla al paquete.'
                );
            } catch (\Exception $e) {
                return $this->storeRedirect(
                    $request,
                    route('preregistrations.show', $preregistration->id),
                    'Preregistro creado, pero hubo un error al subir la foto: '.$e->getMessage()
                );
            }
        }

        return $this->storeRedirect(
            $request,
            route('preregistrations.label', $preregistration->id),
            'Preregistro creado. Imprime la etiqueta.',
            'No se subió foto.'
        );
    }

    /**
     * Paquete que llegó a Nicaragua en un saco ya enviado sin registrarse en Miami:
     * queda dentro de ese saco, escaneado y en bodega NIC, sin pasar por el saco aéreo abierto.
     */
    protected function storeArrivedInNic(StorePreregistrationRequest $request, array $data): Response
    {
        $sack = Consolidation::findOrFail((int) $data['arrived_consolidation_id']);
        unset($data['arrived_consolidation_id']);

        try {
            $preregistration = DB::transaction(function () use ($data, $sack) {
                $now = now();
                $preregistration = Preregistration::create(array_merge($data, [
                    'status' => 'IN_WAREHOUSE_NIC',
                    'received_nic_at' => $now,
                    'registered_in_nic' => true,
                    'warehouse_code' => $this->warehouseService->generateWarehouseCode(),
                ]));

                $item = $preregistration->consolidationItem()->first();
                if ($item) {
                    $item->update(['scanned_at' => $now]);
                } else {
                    ConsolidationItem::create([
                        'consolidation_id' => $sack->id,
                        'preregistration_id' => $preregistration->id,
                        'scanned_at' => $now,
                    ]);
                }

                return $preregistration;
            });
            $this->attachPrealertMatch($preregistration);
        } catch (\Throwable $e) {
            \Log::error('Preregistration arrived-in-NIC store failed', ['exception' => $e->getMessage(), 'sack' => $sack->id]);

            return $this->storeError($request, 'No se pudo guardar el paquete. '.$e->getMessage());
        }

        $linkedSack = $preregistration->consolidationItem()->with('consolidation')->first()?->consolidation ?? $sack;
        $user = $request->user();
        $viaNic = $user?->hasPermission(\App\Support\Permission::MODULE_NIC) ?? false;

        try {
            $this->photoService->uploadPhoto($preregistration, $request->file('photo'));
        } catch (\Throwable $e) {
            return $this->storeRedirect(
                $request,
                $viaNic
                    ? route('nic-consolidations.show', $linkedSack->id)
                    : route('preregistrations.show', $preregistration->id),
                'Paquete registrado en '.$linkedSack->code.', pero hubo un error al subir la foto: '.$e->getMessage()
            );
        }

        return $this->storeRedirect(
            $request,
            $viaNic
                ? route('nic-consolidations.arrived-label', $preregistration->id)
                : route('preregistrations.label', $preregistration->id),
            'Paquete registrado en '.$linkedSack->code.' y recibido en Nicaragua. Imprime la etiqueta.'
        );
    }

    /**
     * Drop off paso a paso: guardar un bulto, redirigir a imprimir su etiqueta, luego el usuario continúa con el siguiente.
     */
    protected function storeDropoffBultoStep(StorePreregistrationRequest $request, array $data): Response
    {
        $step = (int) $request->input('dropoff_step', 1);
        $total = (int) $request->input('bultos_count', 1);
        $total = min(max($total, 1), 20);

        if ($step === 1) {
            // Primer bulto: generar warehouse_code y guardar en sesión
            try {
                $warehouseCode = $this->warehouseService->generateWarehouseCode();
                $dropoffTracking = trim((string) ($data['tracking_external'] ?? ''));
                if ($dropoffTracking === '') {
                    $dropoffTracking = null;
                }
                $row = [
                    'label_name' => $data['label_name'] ?? '',
                    'intake_weight_lbs' => $data['intake_weight_lbs'] ?? 0,
                    'dimension' => $data['dimension'] ?? '',
                    'description' => $data['description'] ?? null,
                ];
                $preregistration = Preregistration::create([
                    'intake_type' => 'DROP_OFF',
                    'warehouse_code' => $warehouseCode,
                    'agency_id' => $data['agency_id'],
                    'service_type' => $data['service_type'],
                    'status' => 'RECEIVED_MIAMI',
                    'tracking_external' => $dropoffTracking,
                    'label_name' => $row['label_name'],
                    'intake_weight_lbs' => $row['intake_weight_lbs'],
                    'dimension' => $row['dimension'],
                    'description' => $row['description'],
                    'bulto_index' => 1,
                    'bultos_total' => $total,
                ]);
                $this->attachPrealertMatch($preregistration);
                $this->clientMailer->notifyReceivedInMiami($preregistration);
                if ($request->hasFile('photo')) {
                    $this->photoService->uploadPhoto($preregistration, $request->file('photo'));
                }
                session([
                    'dropoff_warehouse_code' => $warehouseCode,
                    'dropoff_bultos_total' => $total,
                    'dropoff_agency_id' => $data['agency_id'],
                    'dropoff_service_type' => $data['service_type'],
                    'dropoff_tracking_external' => $dropoffTracking,
                    'dropoff_created_ids' => [$preregistration->id],
                ]);

                return $this->storeRedirect(
                    $request,
                    route('preregistrations.label', $preregistration->id),
                    "Bulto 1 de {$total} guardado. Imprime esta etiqueta y luego continúa con el siguiente."
                );
            } catch (\Throwable $e) {
                \Log::error('Preregistration storeDropoffBultoStep step 1 failed', ['exception' => $e->getMessage()]);

                return $this->storeError($request, 'No se pudo guardar. '.$e->getMessage());
            }
        }

        // Paso 2 en adelante: usar datos de sesión
        $warehouseCode = session('dropoff_warehouse_code');
        $agencyId = session('dropoff_agency_id');
        $serviceType = session('dropoff_service_type');
        $trackingExternal = session('dropoff_tracking_external');
        $createdIds = session('dropoff_created_ids', []);
        $sessionTotal = (int) session('dropoff_bultos_total', 0);
        $alreadyHasStep = $warehouseCode
            ? Preregistration::query()
                ->where('intake_type', 'DROP_OFF')
                ->where('warehouse_code', $warehouseCode)
                ->where('bulto_index', $step)
                ->exists()
            : true;

        if (! $warehouseCode || $sessionTotal < 2 || $step < 2 || $step > $sessionTotal || $alreadyHasStep) {
            session()->forget(['dropoff_warehouse_code', 'dropoff_bultos_total', 'dropoff_agency_id', 'dropoff_service_type', 'dropoff_tracking_external', 'dropoff_created_ids']);

            return $this->storeRedirect(
                $request,
                route('preregistrations.create'),
                'Sesión de drop off expirada o inválida. Comienza de nuevo con el bulto 1.',
                null,
                'error'
            );
        }

        try {
            $row = [
                'label_name' => $data['label_name'] ?? '',
                'intake_weight_lbs' => $data['intake_weight_lbs'] ?? 0,
                'dimension' => $data['dimension'] ?? '',
                'description' => $data['description'] ?? null,
            ];
            $preregistration = Preregistration::create([
                'intake_type' => 'DROP_OFF',
                'warehouse_code' => $warehouseCode,
                'agency_id' => $agencyId,
                'service_type' => $serviceType,
                'status' => 'RECEIVED_MIAMI',
                'tracking_external' => $trackingExternal,
                'label_name' => $row['label_name'],
                'intake_weight_lbs' => $row['intake_weight_lbs'],
                'dimension' => $row['dimension'],
                'description' => $row['description'],
                'bulto_index' => $step,
                'bultos_total' => $sessionTotal,
            ]);
            $this->attachPrealertMatch($preregistration);
            $this->clientMailer->notifyReceivedInMiami($preregistration);
            if ($request->hasFile('photo')) {
                $this->photoService->uploadPhoto($preregistration, $request->file('photo'));
            }
            $newIds = array_merge($createdIds, [$preregistration->id]);
            session(['dropoff_created_ids' => $newIds]);

            if ($step >= $sessionTotal) {
                session()->forget(['dropoff_warehouse_code', 'dropoff_bultos_total', 'dropoff_agency_id', 'dropoff_service_type', 'dropoff_tracking_external', 'dropoff_created_ids']);

                return $this->storeRedirect(
                    $request,
                    route('preregistrations.label', $preregistration->id),
                    "Bulto {$step} de {$sessionTotal} guardado. Ya completaste todos los bultos. Imprime esta etiqueta."
                );
            }

            return $this->storeRedirect(
                $request,
                route('preregistrations.label', $preregistration->id),
                "Bulto {$step} de {$sessionTotal} guardado. Imprime esta etiqueta y luego continúa con el siguiente."
            );
        } catch (\Throwable $e) {
            \Log::error('Preregistration storeDropoffBultoStep step > 1 failed', ['exception' => $e->getMessage()]);

            return $this->storeError($request, 'No se pudo guardar. '.$e->getMessage());
        }
    }

    /** Drop Off con varios bultos: un warehouse code, N preregistros (envío único de todos). */
    protected function storeMultiBultoDropoff(StorePreregistrationRequest $request, array $data): Response
    {
        $bultos = $request->input('bultos', []);
        $n = min((int) $request->input('bultos_count', 1), count($bultos));
        if ($n < 1) {
            return $this->storeError($request, 'Indique al menos un bulto.', 'bultos');
        }

        try {
            $warehouseCode = $this->warehouseService->generateWarehouseCode();
            $base = [
                'intake_type' => 'DROP_OFF',
                'warehouse_code' => $warehouseCode,
                'agency_id' => $data['agency_id'],
                'service_type' => $data['service_type'],
                'status' => 'RECEIVED_MIAMI',
                'tracking_external' => ! empty($data['tracking_external']) ? trim((string) $data['tracking_external']) : null,
            ];
            $ids = [];
            for ($i = 0; $i < $n; $i++) {
                $row = $bultos[$i] ?? [];
                $preregistration = Preregistration::create(array_merge($base, [
                    'label_name' => $row['label_name'] ?? '',
                    'intake_weight_lbs' => $row['intake_weight_lbs'] ?? 0,
                    'dimension' => $row['dimension'] ?? '',
                    'description' => $row['description'] ?? null,
                    'bulto_index' => $i + 1,
                    'bultos_total' => $n,
                ]));
                $this->attachPrealertMatch($preregistration);
                $this->clientMailer->notifyReceivedInMiami($preregistration);
                $ids[] = $preregistration->id;
                $photoKey = 'photo_bulto_'.$i;
                if ($request->hasFile($photoKey)) {
                    try {
                        $photo = $request->file($photoKey);
                        if ($photo->getSize() <= 10 * 1024 * 1024 && in_array($photo->getMimeType(), ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'])) {
                            $this->photoService->uploadPhoto($preregistration, $photo);
                        }
                    } catch (\Throwable $e) {
                        \Log::warning('Dropoff multi: photo upload failed for bulto '.($i + 1), ['e' => $e->getMessage()]);
                    }
                }
            }
            $idsParam = implode(',', $ids);

            return $this->storeRedirect(
                $request,
                route('preregistrations.dropoff-labels', ['ids' => $idsParam]),
                "Se crearon {$n} bultos con el mismo código de almacén ({$warehouseCode}). Imprime una etiqueta por cada bulto."
            );
        } catch (\Throwable $e) {
            \Log::error('Preregistration storeMultiBultoDropoff failed', ['exception' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);

            return $this->storeError($request, 'No se pudo guardar los bultos. '.$e->getMessage());
        }
    }

    private function applyRouteFilter($query, mixed $route): void
    {
        $route = strtoupper((string) $route);
        if ($route === \App\Support\ServiceType::SEA) {
            $query->whereIn('service_type', [\App\Support\ServiceType::SEA, \App\Support\ServiceType::CFT]);
        } elseif ($route === \App\Support\ServiceType::AIR) {
            $query->where('service_type', \App\Support\ServiceType::AIR);
        }
    }

    private function attachPrealertMatch(Preregistration $preregistration): ?Prealert
    {
        if (! Schema::hasTable('prealerts')) {
            return null;
        }

        $prealert = Prealert::matchOpenByTracking($preregistration->tracking_external, $preregistration);
        if ($prealert) {
            session()->flash('prealert_matched', $prealert->warehouseNotice());
        }

        return $prealert;
    }

    private function wantsStoreJson(Request $request): bool
    {
        return $request->expectsJson() || $request->ajax();
    }

    private function storeRedirect(Request $request, string $url, string $message, ?string $warning = null, string $flash = 'success'): JsonResponse|RedirectResponse
    {
        $matched = session('prealert_matched');
        if (is_array($matched) && ! empty($matched['name'])) {
            $who = trim(($matched['name'] ?? '').' · '.($matched['agency_name'] ?? ''), ' ·');
            $message = 'Paquete prealertado: '.$who.'. '.$message;
        }

        if ($this->wantsStoreJson($request)) {
            $payload = [
                'message' => $message,
                'redirect_url' => $url,
            ];
            if ($warning) {
                $payload['warning'] = $warning;
            }
            if (is_array($matched)) {
                $payload['prealert'] = $matched;
            }

            return response()->json($payload);
        }

        $redirect = redirect()->to($url)->with($flash, $message);
        if ($warning) {
            $redirect->with('warning', $warning);
        }

        return $redirect;
    }

    private function storeError(Request $request, string $message, string $key = 'general'): JsonResponse|RedirectResponse
    {
        if ($this->wantsStoreJson($request)) {
            return response()->json([
                'message' => $message,
                'errors' => [$key => [$message]],
            ], 422);
        }

        return redirect()->back()->withInput()->withErrors([$key => $message]);
    }

    public function show(string $id)
    {
        $with = [
            'photos',
            'agency',
            'consolidationItem.consolidation',
            'delivery.deliveryNote',
        ];
        if (Schema::hasTable('prealerts')) {
            $with[] = 'prealert.agency';
        }

        $preregistration = Preregistration::with($with)->findOrFail($id);
        if ($preregistration->status !== 'PHOTO_PENDING' && ! filled($preregistration->warehouse_code)) {
            $this->warehouseService->ensureWarehouseCode($preregistration);
        }
        $preregistration->photos->each(function ($photo) {
            $photo->url = asset('storage/'.$photo->path);
        });
        $dropoffLabelIds = [];
        if ($preregistration->warehouse_code && $preregistration->bultos_total && $preregistration->bultos_total > 1) {
            $dropoffLabelIds = Preregistration::where('warehouse_code', $preregistration->warehouse_code)
                ->whereNotNull('bultos_total')
                ->orderBy('bulto_index')
                ->pluck('id')
                ->toArray();
        }

        return view('preregistrations.show', compact('preregistration', 'dropoffLabelIds'));
    }

    public function edit(string $id)
    {
        $preregistration = Preregistration::with('photos', 'agency')->findOrFail($id);
        $preregistration->photos->each(function ($photo) {
            $photo->url = asset('storage/'.$photo->path);
        });
        $agencies = Agency::where('is_active', true)->orderBy('name')->get();
        $slo = $agencies->first(fn (Agency $a) => $a->isRootAccount());
        $sloClients = $slo
            ? $agencies->filter(fn (Agency $a) => $a->isDirectClient() && (int) $a->parent_agency_id === (int) $slo->id)->values()
            : collect();
        $partnerAgencies = $agencies->filter(fn (Agency $a) => ! $a->isDirectClient())->values();
        $partnerAgenciesJson = $partnerAgencies->map(fn (Agency $a) => [
            'id' => $a->id,
            'code' => $a->code,
            'name' => $a->name,
            'is_slo' => $a->isRootAccount(),
        ])->values();
        $sloClientsJson = $sloClients->map(fn (Agency $a) => [
            'id' => $a->id,
            'code' => $a->code,
            'name' => $a->name,
        ])->values();

        $warehousePreview = null;
        if (! $preregistration->warehouse_code) {
            try {
                $warehousePreview = $this->warehouseService->peekNextWarehouseCode();
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return view('preregistrations.edit', compact(
            'preregistration',
            'agencies',
            'partnerAgencies',
            'sloClients',
            'slo',
            'warehousePreview',
            'partnerAgenciesJson',
            'sloClientsJson'
        ));
    }

    public function update(Request $request, string $id)
    {
        $preregistration = Preregistration::findOrFail($id);
        $wasPhotoPending = $preregistration->status === 'PHOTO_PENDING';
        $upperMerge = [];
        foreach (['label_name', 'dimension', 'description'] as $field) {
            if ($request->exists($field) && is_string($request->input($field))) {
                $upperMerge[$field] = Preregistration::toUpper($request->input($field));
            }
        }
        if ($request->exists('tracking_external') && is_string($request->input('tracking_external'))) {
            $upperMerge['tracking_external'] = Preregistration::normalizeTrackingExternal($request->input('tracking_external'));
        }
        $resolvedService = \App\Support\ServiceType::fromRouteAndBilling($request->input('service_route'), $request->input('sea_billing'));
        if ($resolvedService) {
            $request->merge(['service_type' => $resolvedService]);
        } elseif (\App\Support\ServiceType::isTbc($preregistration->service_type) && ! $request->filled('service_route')) {
            $request->merge(['service_type' => \App\Support\ServiceType::TBC]);
        }
        if ($upperMerge !== []) {
            $request->merge($upperMerge);
        }
        $trackingRules = ['nullable', 'string', 'max:255'];
        if ($request->filled('tracking_external')) {
            $trackingRules[] = \Illuminate\Validation\Rule::unique('preregistrations', 'tracking_external')->ignore($preregistration->id);
        }
        $savesPendingWithoutAgency = $wasPhotoPending && ! $request->filled('agency_id');
        $weightRule = match (true) {
            $savesPendingWithoutAgency => 'nullable|numeric|min:0|max:999999.99',
            $wasPhotoPending => 'required|numeric|min:0|max:999999.99',
            default => 'sometimes|numeric|min:0|max:999999.99',
        };
        $data = $request->validate([
            'agency_id' => ($wasPhotoPending ? 'nullable' : 'required').'|exists:agencies,id',
            'label_name' => 'sometimes|string|max:255',
            'service_type' => 'required|'.\App\Support\ServiceType::persistRule(),
            'service_route' => 'nullable|'.\App\Support\ServiceType::captureRouteRule(),
            'sea_billing' => 'required_if:service_route,SEA|nullable|in:LBS,CFT',
            'intake_weight_lbs' => $weightRule,
            'tracking_external' => $trackingRules,
            'dimension' => \App\Support\ServiceType::isCft($request->input('service_type'))
                ? 'required|string|max:100'
                : 'nullable|string|max:100',
            'description' => 'nullable|string|max:500',
        ], [
            'tracking_external.unique' => 'Este tracking ya está registrado en otro paquete. Use otro número o elimine el paquete que lo tiene.',
            'service_type.required' => 'Debe elegir el tipo de servicio.',
            'service_type.in' => 'Debe elegir el tipo de servicio.',
            'sea_billing.required_if' => 'En marítimo elija si se cobra por libra o por pie cúbico.',
            'dimension.required' => 'En pie cúbico la dimensión es obligatoria.',
            'intake_weight_lbs.required' => 'Indique el peso para completar el paquete.',
        ]);
        unset($data['service_route'], $data['sea_billing']);

        // Un pendiente sin agencia guarda los cambios y sigue pendiente;
        // con agencia se completa (RECEIVED_MIAMI + código de almacén si falta).
        $completes = $wasPhotoPending && filled($data['agency_id'] ?? null);
        if (! filled($data['agency_id'] ?? null)) {
            unset($data['agency_id']);
        }
        if ($completes) {
            $data['status'] = 'RECEIVED_MIAMI';
        }
        if ($completes && ! filled($preregistration->warehouse_code) && empty($data['warehouse_code'])) {
            $data['warehouse_code'] = $this->warehouseService->generateWarehouseCode();
        }

        $assigned = isset($data['agency_id']) ? Agency::find((int) $data['agency_id']) : null;
        if ($assigned && $assigned->isRootAccount()) {
            return redirect()->back()->withInput()->withErrors([
                'agency_id' => 'Si el paquete es de SkyLink One, seleccione un cliente propio de SLO.',
            ]);
        }

        if (! \App\Support\ServiceType::matchesRoute($data['service_type'], \App\Support\ServiceType::AIR)) {
            $this->consolidationService->releaseFromOpenAirSack($preregistration);
        }

        $preregistration->update($data);
        $preregistration->refresh();

        if ($wasPhotoPending && $preregistration->status === 'RECEIVED_MIAMI') {
            $this->clientMailer->notifyReceivedInMiami($preregistration);
        }

        // Si venía de captura rápida, al completar mandamos directo a la etiqueta,
        // igual que cuando se guarda un preregistro normal.
        if ($completes && $preregistration->warehouse_code) {
            return redirect()->route('preregistrations.label', $preregistration->id)
                ->with('success', 'Preregistro completado. Imprime la etiqueta para pegarla al paquete.');
        }

        if ($wasPhotoPending && ! $completes) {
            return redirect()->route('preregistrations.show', $preregistration->id)
                ->with('success', 'Cambios guardados. El paquete sigue pendiente hasta que se le asigne la agencia.');
        }

        return redirect()->route('preregistrations.show', $preregistration->id)
            ->with('success', 'Preregistro actualizado.');
    }

    /**
     * Formulario de captura rápida para Courier: tracking opcional + foto nativa.
     */
    public function quickCourier()
    {
        return view('preregistrations.quick-courier', ['scanThenPhoto' => false]);
    }

    /**
     * Captura Courier que primero intenta leer el tracking y luego toma la foto.
     */
    public function trackingPhoto()
    {
        return view('preregistrations.quick-courier', ['scanThenPhoto' => true]);
    }

    /**
     * Guarda un preregistro rápido de Courier con estado PHOTO_PENDING.
     */
    public function storeQuickCourier(Request $request)
    {
        if ($request->exists('tracking_external') && is_string($request->input('tracking_external'))) {
            $request->merge(['tracking_external' => Preregistration::normalizeTrackingExternal($request->input('tracking_external'))]);
        }
        if (! $request->filled('service_type')) {
            $request->merge(['service_type' => \App\Support\ServiceType::AIR]);
        }
        if (! $request->filled('intake_weight_lbs')) {
            $request->merge(['intake_weight_lbs' => null]);
        }
        $data = $request->validate([
            'tracking_external' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('preregistrations', 'tracking_external')->whereNull('deleted_at'),
            ],
            'service_type' => ['required', \App\Support\ServiceType::captureRouteRule()],
            'photo' => 'nullable|file|image|mimes:jpg,jpeg,png,webp|max:10240',
            'photos' => 'nullable|array|max:3',
            'photos.*' => 'file|image|mimes:jpg,jpeg,png,webp|max:10240',
            'intake_weight_lbs' => [
                Rule::requiredIf(fn () => strtoupper((string) $request->input('service_type')) === \App\Support\ServiceType::SEA),
                'nullable',
                'numeric',
                'min:0.01',
                'max:999999.99',
            ],
        ], [
            'service_type.required' => 'Seleccione aéreo, marítimo o TBC si aún no está confirmado.',
            'service_type.in' => 'Seleccione aéreo, marítimo o TBC si aún no está confirmado.',
            'intake_weight_lbs.required' => 'En marítimo el peso es obligatorio.',
            'intake_weight_lbs.min' => 'El peso debe ser mayor a 0.',
        ]);

        $photoFiles = $request->file('photos', []);
        if (empty($photoFiles) && $request->hasFile('photo')) {
            $photoFiles = [$request->file('photo')];
        }
        if (empty($photoFiles)) {
            $message = 'Debes tomar al menos una foto del paquete.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return redirect()->back()->withInput()->withErrors(['photo' => $message]);
        }

        // Algunos campos de la tabla (como label_name) no permiten NULL,
        // así que usamos valores de marcador que luego se podrán editar.
        $serviceType = \App\Support\ServiceType::normalize($data['service_type']);
        $assignsWarehouse = ! \App\Support\ServiceType::isTbc($serviceType);
        $warehouseCode = $assignsWarehouse ? $this->warehouseService->generateWarehouseCode() : null;

        $preregistration = Preregistration::create([
            'intake_type' => 'COURIER',
            'tracking_external' => $data['tracking_external'] ?? null,
            'warehouse_code' => $warehouseCode,
            'label_name' => '[PENDIENTE]',
            'service_type' => $serviceType,
            'intake_weight_lbs' => $data['intake_weight_lbs'] ?? null,
            'status' => 'PHOTO_PENDING',
        ]);
        $prealert = $this->attachPrealertMatch($preregistration);

        foreach ($photoFiles as $photoFile) {
            $this->photoService->uploadPhoto($preregistration, $photoFile);
        }

        try {
            $this->consolidationService->addToOpenAirSack($preregistration);
        } catch (\Throwable $e) {
            report($e);
        }

        $message = filled($preregistration->warehouse_code)
            ? 'Preregistro rápido creado. El código de almacén ya está asignado. Falta completar los datos de etiqueta y agencia.'
            : 'Preregistro rápido creado. Falta completar los datos de etiqueta y agencia.';
        if ($prealert) {
            $message = 'Paquete prealertado: '.$prealert->name
                .($prealert->agency ? ' · '.$prealert->agency->listingAccountLabel() : '')
                .'. '.$message;
        }

        $redirectUrl = route('preregistrations.show', $preregistration->id);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'redirect_url' => $redirectUrl,
                'prealert' => $prealert?->warehouseNotice(),
            ]);
        }

        return redirect()->to($redirectUrl)->with('success', $message);
    }

    public function uploadPhoto(Request $request, string $id)
    {
        $preregistration = Preregistration::findOrFail($id);
        $request->validate(['photo' => 'required|image|mimes:jpg,jpeg,png,webp|max:10240']);
        try {
            if ($preregistration->photos()->count() >= 3) {
                $message = 'Este preregistro ya tiene 3 fotos. Máximo permitido: 3.';
                if ($request->expectsJson()) {
                    return response()->json(['message' => $message], 422);
                }

                return redirect()->route('preregistrations.show', $preregistration->id)->with('error', $message);
            }

            $photo = $this->photoService->uploadPhoto($preregistration, $request->file('photo'));

            if ($request->expectsJson()) {
                return response()->json([
                    'id' => $photo->id,
                    'url' => asset('storage/'.$photo->path),
                    'message' => 'Foto subida.',
                    'photos_count' => $preregistration->photos()->count(),
                ]);
            }

            return redirect()->route('preregistrations.show', $preregistration->id)->with('success', 'Foto subida.');
        } catch (\Exception $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return redirect()->route('preregistrations.show', $preregistration->id)->with('error', $e->getMessage());
        }
    }

    public function destroyPhoto(Request $request, string $id, PreregistrationPhoto $photo)
    {
        $preregistration = Preregistration::findOrFail($id);
        if ((int) $photo->preregistration_id !== (int) $preregistration->id) {
            abort(404);
        }

        if (! $preregistration->canDeleteSavedPhotos()) {
            $message = 'El paquete ya está completo. Debe quedar al menos una foto de respaldo.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->with('error', $message);
        }

        $this->photoService->deletePhoto($photo);
        $message = 'Foto eliminada.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'photos_count' => $preregistration->photos()->count(),
            ]);
        }

        return back()->with('success', $message);
    }

    public function movePhoto(Request $request, string $id, PreregistrationPhoto $photo)
    {
        if (! Schema::hasColumn('preregistration_photos', 'sort_order')) {
            return redirect()->route('preregistrations.edit', $id)
                ->with('error', 'La base de datos aún no tiene la columna de orden de fotos. Ejecute en el servidor: php artisan migrate --force');
        }

        $preregistration = Preregistration::findOrFail($id);
        if ((int) $photo->preregistration_id !== (int) $preregistration->id) {
            abort(404);
        }

        $request->validate([
            'direction' => ['required', Rule::in(['up', 'down'])],
        ]);

        $photos = $preregistration->photos()->orderBy('sort_order')->orderBy('id')->get();
        $index = $photos->search(fn (PreregistrationPhoto $p) => (int) $p->id === (int) $photo->id);
        if ($index === false) {
            abort(404);
        }

        $offset = $request->input('direction') === 'up' ? -1 : 1;
        $swapIndex = $index + $offset;
        if ($swapIndex < 0 || $swapIndex >= $photos->count()) {
            return redirect()->route('preregistrations.edit', $preregistration->id)
                ->with('error', 'No se puede mover la foto en esa dirección.');
        }

        $a = $photos[$index];
        $b = $photos[$swapIndex];
        $orderA = (int) $a->sort_order;
        $orderB = (int) $b->sort_order;
        $a->sort_order = $orderB;
        $b->sort_order = $orderA;
        $a->save();
        $b->save();

        return redirect()->route('preregistrations.edit', $preregistration->id)
            ->with('success', 'Orden de las fotos actualizado.');
    }

    /**
     * Corrige solo el tracking de un paquete de captura rápida que sigue pendiente de datos.
     */
    public function updateTracking(Request $request, string $id)
    {
        $preregistration = Preregistration::findOrFail($id);
        if ($preregistration->status !== 'PHOTO_PENDING') {
            return redirect()->route('preregistrations.show', $preregistration->id)
                ->with('error', 'Solo se puede corregir el tracking aquí mientras el paquete está pendiente de datos. Use Editar.');
        }

        $request->merge([
            'tracking_external' => Preregistration::normalizeTrackingExternal((string) $request->input('tracking_external', '')),
        ]);
        $data = $request->validate([
            'tracking_external' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('preregistrations', 'tracking_external')
                    ->ignore($preregistration->id)
                    ->whereNull('deleted_at'),
            ],
        ], [
            'tracking_external.unique' => 'Este tracking ya está registrado en otro paquete.',
        ]);

        $preregistration->update(['tracking_external' => $data['tracking_external'] ?? null]);
        if (filled($preregistration->tracking_external)) {
            $this->attachPrealertMatch($preregistration);
        }

        return redirect()->route('preregistrations.show', $preregistration->id)
            ->with('success', filled($preregistration->tracking_external) ? 'Tracking actualizado.' : 'Tracking borrado.');
    }

    public function updateServiceType(Request $request, string $id)
    {
        $preregistration = Preregistration::with(['consolidationItem', 'delivery'])->findOrFail($id);
        $resolved = \App\Support\ServiceType::fromRouteAndBilling($request->input('service_route'), $request->input('sea_billing'));
        if ($resolved) {
            $request->merge(['service_type' => $resolved]);
        }
        $validated = $request->validate([
            'service_type' => 'required|'.\App\Support\ServiceType::rule(),
            'service_route' => 'nullable|'.\App\Support\ServiceType::routeRule(),
            'sea_billing' => 'required_if:service_route,SEA|nullable|in:LBS,CFT',
        ], [
            'service_type.required' => 'Seleccione un tipo de servicio.',
            'service_type.in' => 'El servicio debe ser aéreo o marítimo, y en marítimo por libra o pie cúbico.',
            'sea_billing.required_if' => 'En marítimo elija si se cobra por libra o por pie cúbico.',
        ]);

        $newType = \App\Support\ServiceType::normalize($validated['service_type']);
        if (\App\Support\ServiceType::isTbc($newType)) {
            return redirect()->route('preregistrations.show', $preregistration->id)
                ->with('error', 'Confirme si el paquete es aéreo o marítimo.');
        }
        $oldType = \App\Support\ServiceType::normalize($preregistration->service_type);
        if ($oldType === $newType) {
            return redirect()->route('preregistrations.show', $preregistration->id)
                ->with('success', 'El servicio ya era '.\App\Support\ServiceType::label($newType).'.');
        }

        $leavesAirSack = ! \App\Support\ServiceType::matchesRoute($newType, \App\Support\ServiceType::AIR)
            && $this->isInOpenAirSack($preregistration);
        if (! $leavesAirSack && ! $this->canEditServiceType($preregistration)) {
            return redirect()->route('preregistrations.show', $preregistration->id)
                ->with('error', 'No se puede cambiar el servicio de un paquete que ya está en saco, en entrega o más adelante en el proceso.');
        }

        if ($leavesAirSack) {
            $this->consolidationService->releaseFromOpenAirSack($preregistration);
        }
        $preregistration->update(['service_type' => $newType]);

        return redirect()->route('preregistrations.show', $preregistration->id)
            ->with('success', \App\Support\ServiceType::isTbc($oldType)
                ? 'Vía confirmada: '.\App\Support\ServiceType::label($newType).'. Ya puede ir a un saco.'
                : 'Servicio actualizado: '.\App\Support\ServiceType::label($oldType).' → '.\App\Support\ServiceType::label($newType).'.');
    }

    private function isInOpenAirSack(Preregistration $preregistration): bool
    {
        $sack = $preregistration->consolidationItem?->consolidation;

        return $sack
            && $sack->service_type === \App\Support\ServiceType::AIR
            && $sack->status === 'OPEN'
            && ! $sack->is_single
            && ! $preregistration->delivery
            && in_array($preregistration->status, ['PHOTO_PENDING', 'RECEIVED_MIAMI'], true);
    }

    private function canEditServiceType(Preregistration $preregistration): bool
    {
        if ($preregistration->consolidationItem || $preregistration->delivery) {
            return false;
        }

        return in_array($preregistration->status, ['PHOTO_PENDING', 'RECEIVED_MIAMI', 'CANCELLED'], true);
    }

    private function applyConsolidationFilter(Builder $query, ?string $value): void
    {
        if ($value === 'pending') {
            $query->whereDoesntHave('consolidationItem')
                ->whereIn('status', ['PHOTO_PENDING', 'RECEIVED_MIAMI']);

            return;
        }

        if ($value === 'assigned') {
            $query->whereHas('consolidationItem');

            return;
        }

        if ($value === 'registered_nic') {
            $query->where('registered_in_nic', true);
        }
    }

    public function createArrived(Request $request, string $id)
    {
        $request->merge(['arrived_consolidation_id' => $id]);

        return $this->create($request);
    }

    public function storeArrived(StorePreregistrationRequest $request)
    {
        abort_unless($request->isArrivedInNic(), 404);

        return $this->store($request);
    }

    public function arrivedLabel(Request $request, string $id)
    {
        $preregistration = Preregistration::with(['agency', 'agency.parent', 'consolidationItem'])->findOrFail($id);
        abort_unless($preregistration->registered_in_nic, 404);

        $sackId = $preregistration->consolidationItem?->consolidation_id;

        return $this->renderLabel(
            $request,
            $preregistration,
            'nic-consolidations.arrived-label',
            $sackId ? route('nic-consolidations.show', $sackId) : route('nic-consolidations.index'),
            'Volver al saco'
        );
    }

    public function label(Request $request, string $id)
    {
        $preregistration = Preregistration::with(['agency', 'agency.parent'])->findOrFail($id);

        return $this->renderLabel(
            $request,
            $preregistration,
            'preregistrations.label',
            route('preregistrations.show', $preregistration->id),
            'Volver al preregistro'
        );
    }

    private function renderLabel(Request $request, Preregistration $preregistration, string $labelRouteName, string $labelBackUrl, string $labelBackText)
    {
        if ($preregistration->status === 'PHOTO_PENDING') {
            if (filled($preregistration->warehouse_code)) {
                return redirect()->route('preregistrations.control-label', array_filter([
                    'id' => $preregistration->id,
                    'format' => $request->query('format'),
                    'paper' => $request->query('paper'),
                    'autoprint' => $request->query('autoprint'),
                ], fn ($value) => $value !== null && $value !== ''));
            }

            return redirect()->route('preregistrations.edit', $preregistration->id)
                ->with('error', 'Complete y guarde el preregistro para asignar el código de almacén.');
        }
        if (empty($preregistration->warehouse_code)) {
            $this->warehouseService->ensureWarehouseCode($preregistration);
        }
        $dropoffNextStep = $preregistration->nextMissingDropoffIndex();
        $dropoffTotal = $dropoffNextStep ? (int) $preregistration->bultos_total : null;

        $labelFormat = $this->resolveLabelPaperFormat($request);

        // Usar el mismo diseño nuevo de etiqueta para cualquier agencia/servicio.
        return view('preregistrations.label-skylink-one', compact('preregistration', 'dropoffNextStep', 'dropoffTotal', 'labelFormat', 'labelRouteName', 'labelBackUrl', 'labelBackText'));
    }

    /**
     * Pegatina de control (captura rápida marítima): solo logo PrimeTrack + warehouse + barcode.
     */
    public function controlLabel(Request $request, string $id)
    {
        $preregistration = Preregistration::findOrFail($id);
        if (empty($preregistration->warehouse_code)) {
            if ($preregistration->status === 'PHOTO_PENDING') {
                return redirect()->route('preregistrations.edit', $preregistration->id)
                    ->with('error', 'Complete y guarde el preregistro para asignar el código de almacén.');
            }

            return redirect()->route('preregistrations.label', $preregistration->id);
        }

        $labelFormat = $this->resolveLabelPaperFormat($request);

        return view('preregistrations.label-control', compact('preregistration', 'labelFormat'));
    }

    /** Imprimir todas las etiquetas de un dropoff (varios bultos mismo warehouse). Query: ids=1,2,3 */
    public function dropoffLabels(Request $request)
    {
        $ids = array_filter(array_map('intval', explode(',', $request->query('ids', ''))));
        if (empty($ids)) {
            return redirect()->route('preregistrations.index')->with('error', 'No se indicaron preregistros.');
        }
        $preregistrations = Preregistration::with(['agency', 'agency.parent'])
            ->whereIn('id', $ids)
            ->orderBy('bulto_index')
            ->get();
        if ($preregistrations->isEmpty()) {
            return redirect()->route('preregistrations.index')->with('error', 'No se encontraron preregistros.');
        }
        $labelFormat = $this->resolveLabelPaperFormat($request);

        return view('preregistrations.dropoff-labels', compact('preregistrations', 'labelFormat'));
    }

    private function hydrateDropoffSession(Preregistration $preregistration): bool
    {
        $next = $preregistration->nextMissingDropoffIndex();
        if ($next === null) {
            return false;
        }

        $members = $preregistration->dropoffGroupMembers();
        $first = $members->first() ?? $preregistration;
        session([
            'dropoff_warehouse_code' => $preregistration->warehouse_code,
            'dropoff_bultos_total' => (int) $preregistration->bultos_total,
            'dropoff_agency_id' => $first->agency_id,
            'dropoff_service_type' => $first->service_type,
            'dropoff_tracking_external' => $first->tracking_external,
            'dropoff_created_ids' => $members->pluck('id')->all(),
        ]);

        return true;
    }

    /**
     * Papel de etiqueta: 4×6 (por defecto) o 2.25×4 para drivers que solo exponen ese tamaño (ej. térmicas estrechas).
     * Query: ?format=narrow | ?format=225x4 | ?paper=225x4
     */
    private function resolveLabelPaperFormat(Request $request): string
    {
        $f = strtolower((string) $request->query('format', ''));
        $p = strtolower((string) $request->query('paper', ''));

        if (in_array($f, ['narrow', '225x4', '2.25x4'], true) || in_array($p, ['225x4', '2.25x4', 'narrow'], true)) {
            return 'narrow';
        }

        return '4x6';
    }

    public function destroy(string $id)
    {
        if (! auth()->user()?->hasPermission(\App\Support\Permission::ACTION_DELETE_PREREGISTRATION)) {
            return redirect()->route('preregistrations.index', session('preregistrations_index_filters', []))
                ->with('error', 'No tiene permiso para eliminar preregistros.');
        }

        $preregistration = Preregistration::findOrFail($id);

        if (! in_array($preregistration->status, ['PHOTO_PENDING', 'RECEIVED_MIAMI', 'CANCELLED'], true)) {
            return redirect()->route('preregistrations.index', session('preregistrations_index_filters', []))
                ->with('error', 'No se puede eliminar un preregistro en proceso (solo se permite pendiente por completar, Recibido Miami o Cancelado).');
        }

        if ($preregistration->delivery()->exists()) {
            return redirect()->route('preregistrations.index', session('preregistrations_index_filters', []))
                ->with('error', 'No se puede eliminar: el preregistro ya tiene entrega.');
        }

        if ($preregistration->consolidationItem()->exists() && ! $this->isInOpenAirSack($preregistration)) {
            $unit = $preregistration->consolidationItem?->consolidation?->unitNoun() ?? 'saco o contenedor';

            return redirect()->route('preregistrations.index', session('preregistrations_index_filters', []))
                ->with('error', 'No se puede eliminar: el preregistro está en un '.$unit.'.');
        }

        $this->consolidationService->releaseFromOpenAirSack($preregistration);
        $preregistration->delete();

        return redirect()->route('preregistrations.index', session('preregistrations_index_filters', []))
            ->with('success', 'Preregistro eliminado.');
    }
}
