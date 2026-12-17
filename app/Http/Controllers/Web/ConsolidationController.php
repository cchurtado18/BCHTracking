<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreConsolidationRequest;
use App\Http\Requests\StoreConsolidationScanRequest;
use App\Models\Consolidation;
use App\Models\ConsolidationItem;
use App\Models\Preregistration;
use App\Services\ConsolidationService;
use App\Support\ServiceType;
use App\Support\TrackingCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ConsolidationController extends Controller
{
    public function __construct(protected ConsolidationService $consolidationService) {}

    /**
     * "Enviado" = va en camino (aún tiene paquetes sin escanear en Nicaragua).
     * "Recibido" = enviado y todo su contenido ya se escaneó en Nicaragua.
     */
    private function applyIndexFilters($query, Request $request): void
    {
        $status = (string) $request->input('status', '');
        if ($status === 'SENT') {
            $query->inTransitToNic();
        } elseif ($status === 'RECEIVED') {
            $query->where(fn ($q) => $q->where('status', 'RECEIVED')->orWhere(fn ($r) => $r->receivedInNic()));
        } elseif ($status !== '') {
            $query->where('status', $status);
        }
        if ($request->filled('service_type')) {
            $query->where('service_type', $request->service_type);
        }
    }

    public function index(Request $request)
    {
        if ($request->has('clear_filters')) {
            session()->forget('consolidations_index_filters');

            return redirect()->route('consolidations.index');
        }

        $filterKeys = ['status', 'service_type'];
        if (! $request->hasAny($filterKeys) && session()->has('consolidations_index_filters')) {
            return redirect()->route('consolidations.index', session('consolidations_index_filters'));
        }
        if ($request->hasAny($filterKeys)) {
            session(['consolidations_index_filters' => $request->only($filterKeys)]);
        }

        $query = Consolidation::withCount(['items', 'children'])->whereNull('parent_id');
        $this->applyIndexFilters($query, $request);

        $consolidations = $query->orderBy('created_at', 'desc')->paginate(15)->withQueryString();
        $receivedIds = Consolidation::query()
            ->whereIn('id', $consolidations->getCollection()->pluck('id'))
            ->receivedInNic()
            ->pluck('id')
            ->all();

        // Estadísticas con los mismos filtros
        $statsQuery = Consolidation::query()->whereNull('parent_id');
        $this->applyIndexFilters($statsQuery, $request);
        $statsTotal = $statsQuery->count();
        $statsOpen = (clone $statsQuery)->where('status', 'OPEN')->count();
        $statsSent = (clone $statsQuery)->inTransitToNic()->count();
        $statsReceived = (clone $statsQuery)->where(fn ($q) => $q->where('status', 'RECEIVED')->orWhere(fn ($r) => $r->receivedInNic()))->count();
        $statsAir = (clone $statsQuery)->where('service_type', 'AIR')->count();
        $statsSea = (clone $statsQuery)->where('service_type', 'SEA')->count();

        return view('consolidations.index', compact('consolidations', 'receivedIds', 'statsTotal', 'statsOpen', 'statsSent', 'statsReceived', 'statsAir', 'statsSea'));
    }

    public function create()
    {
        return view('consolidations.create', [
            'openAir' => $this->consolidationService->openPrimaryFor(ServiceType::AIR),
            'openSea' => $this->consolidationService->openPrimaryFor(ServiceType::SEA),
        ]);
    }

    /**
     * Abre un saco aéreo o contenedor marítimo vacío. Solo uno abierto a la vez.
     */
    public function storeEmpty(Request $request)
    {
        $data = $request->validate([
            'service_type' => 'required|'.ServiceType::routeRule(),
        ]);

        try {
            $consolidation = $this->consolidationService->openPrimary($data['service_type']);
        } catch (\RuntimeException $e) {
            return redirect()->route('consolidations.create')->with('error', $e->getMessage());
        }

        return redirect()->route('consolidations.show', $consolidation->id)
            ->with('success', $consolidation->unitNounTitle().' '.$consolidation->code.' abierto. Los paquetes que se reciban entran aquí.');
    }

    public function createSelect()
    {
        $availablePreregistrations = Preregistration::where('status', 'RECEIVED_MIAMI')
            ->whereDoesntHave('consolidationItem')
            ->orderBy('created_at', 'desc')
            ->get()
            ->groupBy('service_type');

        $availableByServiceType = [
            'AIR' => $availablePreregistrations->get('AIR', collect()),
            'SEA' => $availablePreregistrations->get('SEA', collect())
                ->concat($availablePreregistrations->get('CFT', collect()))
                ->values(),
        ];

        return view('consolidations.create-select', compact('availableByServiceType'));
    }

    public function createScan()
    {
        return view('consolidations.create-scan');
    }

    public function lookupScan(Request $request): JsonResponse
    {
        $code = ConsolidationService::normalizeScanCode((string) $request->query('code', ''));
        $serviceType = strtoupper(trim((string) $request->query('service_type', ServiceType::AIR)));
        if (! in_array($serviceType, [ServiceType::AIR, ServiceType::SEA], true)) {
            $serviceType = ServiceType::AIR;
        }

        $claimed = max(0, (int) $request->query('claimed', 0));

        return response()->json($this->consolidationService->scanPreview($code, $serviceType, $claimed));
    }

    public function store(StoreConsolidationRequest $request)
    {
        $data = $request->validated();
        $ids = $data['preregistration_ids'] ?? [];
        unset($data['preregistration_ids']);
        try {
            $consolidation = $this->consolidationService->openPrimary($data['service_type'], $data);
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        if (is_array($ids)) {
            foreach ($ids as $preregId) {
                $pre = Preregistration::find($preregId);
                if ($pre && $pre->status === 'RECEIVED_MIAMI' && ServiceType::matchesRoute($pre->service_type, $consolidation->service_type) && ! $pre->consolidationItem) {
                    ConsolidationItem::create([
                        'consolidation_id' => $consolidation->id,
                        'preregistration_id' => $pre->id,
                    ]);
                }
            }
        }

        return redirect()->route('consolidations.label', $consolidation->id)
            ->with('success', $consolidation->unitNounTitle().' creado. Imprime la etiqueta para pegarla.');
    }

    public function storeScan(StoreConsolidationScanRequest $request)
    {
        $codes = collect($request->input('entry_codes', []))
            ->map(fn ($c) => strtoupper(trim((string) $c)))
            ->filter()
            ->values();

        if ($codes->isEmpty()) {
            return redirect()->route('consolidations.create-scan')
                ->withInput($request->except('entry_codes'))
                ->with('error', 'Agregue al menos un código escaneado antes de crear el '.$this->unitNoun($request->input('service_type')).'.');
        }

        $sackService = $request->validated()['service_type'];
        try {
            $this->consolidationService->assertCanOpenPrimary($sackService);
        } catch (\RuntimeException $e) {
            return redirect()->route('consolidations.create-scan')
                ->withInput($request->except('entry_codes'))
                ->with('error', $e->getMessage());
        }
        foreach ($codes as $code) {
            $anyMatch = $this->consolidationService->findAvailableForScan($code, $sackService, true);
            if ($anyMatch && ServiceType::isTbc($anyMatch->service_type)) {
                return redirect()->route('consolidations.create-scan')
                    ->withInput($request->except('entry_codes'))
                    ->withErrors([
                        'entry_codes' => "El código {$code} está TBC. Confirme si es aéreo o marítimo antes de meterlo en un saco.",
                    ]);
            }
            if ($anyMatch && $anyMatch->service_type && ! ServiceType::matchesRoute($anyMatch->service_type, $sackService)) {
                $sackLabel = ServiceType::routeLabelLower($sackService);
                $pkgLabel = ServiceType::routeLabelLower($anyMatch->service_type);

                return redirect()->route('consolidations.create-scan')
                    ->withInput($request->except('entry_codes'))
                    ->withErrors([
                        'entry_codes' => "El código {$code} corresponde a un paquete {$pkgLabel} en preregistro, no {$sackLabel}. Cambie el tipo de servicio o elimine ese código de la lista.",
                    ]);
            }
        }

        $consolidation = DB::transaction(function () use ($request, $codes) {
            $consolidation = $this->consolidationService->openPrimary($request->validated()['service_type'], [
                'transport_number' => $request->validated()['transport_number'] ?? null,
                'notes' => $request->validated()['notes'] ?? null,
            ]);

            foreach ($codes as $code) {
                $pre = $this->consolidationService->findAvailableForScan($code, $consolidation->service_type);
                if ($pre) {
                    $this->fillTrackingFromScanIfMissing($pre, $code);
                    ConsolidationItem::create([
                        'consolidation_id' => $consolidation->id,
                        'preregistration_id' => $pre->id,
                        'unmatched_code' => null,
                    ]);

                    continue;
                }

                if ($this->codeAlreadyInConsolidation($consolidation, $code)) {
                    continue;
                }

                ConsolidationItem::create([
                    'consolidation_id' => $consolidation->id,
                    'preregistration_id' => null,
                    'unmatched_code' => $code,
                ]);
            }

            return $consolidation;
        });

        return redirect()->route('consolidations.label', $consolidation->id)
            ->with('success', $consolidation->unitNounTitle().' creado por escaneo. Imprime la etiqueta para pegarla.');
    }

    public function label(string $id)
    {
        $consolidation = $this->loadResolvedConsolidation($id);
        $report = $this->consolidationService->getReport($consolidation);

        return view('consolidations.label', compact('consolidation', 'report'));
    }

    /**
     * Reporte imprimible y actualizado del contenido actual del saco.
     */
    public function report(string $id)
    {
        $consolidation = Consolidation::with([
            'items' => fn ($query) => $query
                ->with('preregistration.agency')
                ->orderBy('id'),
        ])->findOrFail($id);
        if ($this->consolidationService->resolveUnmatchedItems($consolidation) > 0) {
            $consolidation->load([
                'items' => fn ($query) => $query
                    ->with('preregistration.agency')
                    ->orderBy('id'),
            ]);
        }
        $report = $this->consolidationService->getReport($consolidation);

        return view('consolidations.report', compact('consolidation', 'report'));
    }

    public function show(Request $request, string $id)
    {
        $consolidation = $this->loadResolvedConsolidation($id);
        $consolidation->load(['parent', 'children.items.preregistration']);
        $report = $this->consolidationService->getReport($consolidation);
        $containerSummary = $consolidation->isContainer()
            ? $this->consolidationService->containerSummary($consolidation)
            : null;

        $mode = in_array($request->query('mode'), ['scan', 'select'], true) ? $request->query('mode') : null;

        $availablePreregistrations = collect();
        if ($consolidation->status === 'OPEN' && $mode === 'select') {
            $availablePreregistrations = Preregistration::where('status', 'RECEIVED_MIAMI')
                ->whereIn('service_type', ServiceType::servicesForRoute($consolidation->service_type))
                ->whereDoesntHave('consolidationItem')
                ->orderBy('created_at', 'desc')
                ->get(['id', 'warehouse_code', 'tracking_external', 'label_name', 'service_type', 'intake_weight_lbs', 'bulto_index', 'bultos_total', 'created_at']);
        }

        return view('consolidations.show', compact('consolidation', 'report', 'availablePreregistrations', 'mode', 'containerSummary'));
    }

    public function edit(string $id)
    {
        $consolidation = Consolidation::findOrFail($id);

        return view('consolidations.edit', compact('consolidation'));
    }

    public function update(Request $request, string $id)
    {
        $consolidation = Consolidation::findOrFail($id);
        if ($consolidation->status === 'CANCELLED') {
            return redirect()->route('consolidations.show', $consolidation->id)
                ->with('error', 'No se puede editar un '.$consolidation->unitNoun().' cancelado.');
        }
        $data = $request->validate([
            'notes' => 'nullable|string|max:1000',
            'transport_number' => 'nullable|string|max:80',
        ]);
        $transport = strtoupper(trim((string) ($data['transport_number'] ?? '')));
        $payload = [
            'transport_number' => $transport !== '' ? $transport : null,
        ];
        if ($consolidation->status === 'OPEN') {
            $payload['notes'] = $data['notes'] ?? null;
        }
        $consolidation->update($payload);

        return redirect()->route('consolidations.show', $consolidation->id)->with('success', 'Actualizado.');
    }

    public function destroy(string $id)
    {
        $consolidation = Consolidation::findOrFail($id);
        if ($consolidation->status !== 'OPEN') {
            return redirect()->route('consolidations.index')->with('error', 'Solo se pueden eliminar '.$consolidation->unitNoun(true).' abiertos.');
        }
        if ($consolidation->children()->exists()) {
            return redirect()->route('consolidations.show', $consolidation->id)
                ->with('error', 'Este contenedor tiene E-containers. Elimínelos primero.');
        }
        $parentId = $consolidation->parent_id;
        $unit = $consolidation->unitNounTitle();
        $consolidation->load(['items.preregistration']);
        $consolidation->delete();

        if ($parentId) {
            return redirect()->route('consolidations.show', $parentId)->with('success', $unit.' eliminado.');
        }

        return redirect()->route('consolidations.index')->with('success', $unit.' eliminado.');
    }

    public function addItem(Request $request, string $id)
    {
        $consolidation = Consolidation::findOrFail($id);
        if ($consolidation->status !== 'OPEN') {
            return back()->with('error', 'Solo se pueden agregar items a '.$consolidation->unitNoun(true).' abiertos.');
        }
        $preregId = $request->input('preregistration_id');
        $pre = Preregistration::find($preregId);
        if (! $pre) {
            return back()->with('error', 'Preregistro no encontrado.');
        }
        if ($pre->status !== 'RECEIVED_MIAMI') {
            return back()->with('error', 'El preregistro debe estar en Miami.');
        }
        if ($pre->consolidationItem) {
            return back()->with('error', 'El preregistro ya está en otro '.$pre->consolidationItem->consolidation?->unitNoun().'.');
        }
        if (ServiceType::isTbc($pre->service_type)) {
            return back()->with('error', 'Este paquete está TBC. Confirme si es aéreo o marítimo antes de meterlo en un saco.');
        }
        if (! ServiceType::matchesRoute($pre->service_type, $consolidation->service_type)) {
            return back()->with('error', 'El tipo de servicio no coincide.');
        }
        ConsolidationItem::create([
            'consolidation_id' => $consolidation->id,
            'preregistration_id' => $pre->id,
        ]);

        return back()->with('success', 'Item agregado.');
    }

    /**
     * Agrega un ítem mediante un código escaneado (tracking o warehouse).
     */
    public function addItemByScan(Request $request, string $id)
    {
        $consolidation = Consolidation::findOrFail($id);
        $unit = $consolidation->unitNoun();
        if ($consolidation->status !== 'OPEN') {
            return redirect()->route('consolidations.show', $consolidation->id)
                ->with('error', 'Solo se pueden agregar ítems a '.$consolidation->unitNoun(true).' abiertos.');
        }

        $request->validate([
            'entry_code' => 'required|string|max:120',
        ]);

        $code = strtoupper(trim((string) $request->input('entry_code')));
        if ($code === '') {
            return redirect()->route('consolidations.show', ['consolidation' => $consolidation->id, 'mode' => 'scan'])
                ->with('error', 'Debe ingresar un código.');
        }

        $anyMatch = $this->consolidationService->findAvailableForScan($code, $consolidation->service_type, true);
        if ($anyMatch && ServiceType::isTbc($anyMatch->service_type)) {
            return redirect()->route('consolidations.show', ['consolidation' => $consolidation->id, 'mode' => 'scan'])
                ->with('error', 'Este paquete está TBC. Confirme si es aéreo o marítimo antes de meterlo en un saco.');
        }
        if ($anyMatch && $anyMatch->service_type && ! ServiceType::matchesRoute($anyMatch->service_type, $consolidation->service_type)) {
            $sackLabel = ServiceType::routeLabelLower($consolidation->service_type);
            $pkgLabel = ServiceType::routeLabelLower($anyMatch->service_type);

            return redirect()->route('consolidations.show', ['consolidation' => $consolidation->id, 'mode' => 'scan'])
                ->with('error', "El código {$code} corresponde a un paquete {$pkgLabel} en preregistro, no {$sackLabel}.");
        }

        $pre = ($anyMatch && (
            ! $anyMatch->service_type
            || ServiceType::matchesRoute($anyMatch->service_type, $consolidation->service_type)
        ))
            ? $anyMatch
            : null;

        if ($pre) {
            $this->fillTrackingFromScanIfMissing($pre, $code);
            ConsolidationItem::create([
                'consolidation_id' => $consolidation->id,
                'preregistration_id' => $pre->id,
                'unmatched_code' => null,
            ]);

            $caption = $pre->bultoCaption();
            $message = $caption
                ? "{$caption} ({$code}) agregado al {$unit}."
                : "Paquete {$code} agregado al {$unit}.";

            return redirect()->route('consolidations.show', ['consolidation' => $consolidation->id, 'mode' => 'scan'])
                ->with('success', $message);
        }

        if ($this->codeAlreadyInConsolidation($consolidation, $code)) {
            return redirect()->route('consolidations.show', ['consolidation' => $consolidation->id, 'mode' => 'scan'])
                ->with('error', "Todos los bultos de {$code} ya están en este {$unit}.");
        }

        ConsolidationItem::create([
            'consolidation_id' => $consolidation->id,
            'preregistration_id' => null,
            'unmatched_code' => $code,
        ]);

        return redirect()->route('consolidations.show', ['consolidation' => $consolidation->id, 'mode' => 'scan'])
            ->with('warning', "Código {$code} agregado al {$unit} sin preregistro asociado.");
    }

    /**
     * Eliminar un ítem específico de un consolidado abierto.
     */
    public function removeItem(string $id, string $itemId)
    {
        $consolidation = Consolidation::findOrFail($id);
        $unit = $consolidation->unitNoun();
        if ($consolidation->status !== 'OPEN') {
            return redirect()->route('consolidations.show', $consolidation->id)
                ->with('error', 'Solo se pueden eliminar ítems de '.$consolidation->unitNoun(true).' abiertos.');
        }

        $item = ConsolidationItem::where('consolidation_id', $consolidation->id)
            ->where('id', $itemId)
            ->first();

        if (! $item) {
            return redirect()->route('consolidations.show', $consolidation->id)
                ->with('error', 'El ítem no existe en este '.$unit.'.');
        }

        $label = $item->preregistration
            ? ($item->preregistration->warehouse_code ?? $item->preregistration->tracking_external ?? $item->preregistration->label_name)
            : $item->unmatched_code;

        $item->delete();

        return redirect()->route('consolidations.show', $consolidation->id)
            ->with('success', "Ítem eliminado del {$unit}".($label ? ": {$label}" : '.'));
    }

    public function markReceiving(string $id)
    {
        $consolidation = Consolidation::findOrFail($id);

        try {
            $this->consolidationService->markReceiving($consolidation);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $consolidation->displayName().' quedó abierto para recibir. Los paquetes nuevos entran aquí automáticamente.');
    }

    public function closeAndOpenNext(string $id)
    {
        $consolidation = Consolidation::findOrFail($id);

        try {
            $next = $this->consolidationService->closeAndOpenNext($consolidation);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('consolidations.show', $next->id)
            ->with('success', $consolidation->displayName().' cerrado. Se abrió '.$next->displayName().' ('.$next->code.').');
    }

    public function storeChild(Request $request, string $id)
    {
        $container = Consolidation::findOrFail($id);
        $data = $request->validate([
            'kind' => 'nullable|in:'.Consolidation::KIND_E_CONTAINER,
        ]);

        try {
            $child = $this->consolidationService->createChild($container, Consolidation::KIND_E_CONTAINER);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('consolidations.show', $container->id)
            ->with('success', $child->displayName().' ('.$child->code.') creado en '.$container->code.'.'.($child->is_receiving ? ' Quedó abierto para recibir paquetería.' : ''));
    }

    public function moveItem(Request $request, string $id): JsonResponse|\Illuminate\Http\RedirectResponse
    {
        $child = Consolidation::with('parent')->findOrFail($id);
        $request->validate(['code' => 'required|string|max:120']);

        try {
            $package = $this->consolidationService->moveIntoChild($child, (string) $request->input('code'));
        } catch (\RuntimeException $e) {
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }

            return back()->with('error', $e->getMessage());
        }

        $message = 'Paquete '.($package->warehouse_code ?: $package->tracking_external).' movido a '.$child->displayName().'.';
        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    public function send(string $id)
    {
        $consolidation = Consolidation::withCount('items')->findOrFail($id);
        $this->consolidationService->resolveUnmatchedItems($consolidation);
        $unit = $consolidation->unitNoun();
        $Unit = $consolidation->unitNounTitle();
        if (! in_array($consolidation->status, ['OPEN', 'CLOSED'], true)) {
            return back()->with('error', 'Solo se pueden enviar '.$consolidation->unitNoun(true).' abiertos o cerrados.');
        }
        if ($consolidation->isChild()) {
            return back()->with('error', 'Este '.$unit.' se envía junto con su contenedor '.$consolidation->parent?->code.'.');
        }
        $familyItems = ConsolidationItem::query()
            ->whereIn('consolidation_id', $this->consolidationService->familyIds($consolidation))
            ->count();
        if ($familyItems < 1) {
            return back()->with('error', 'El '.$unit.' no tiene items.');
        }
        try {
            $this->consolidationService->sendConsolidation($consolidation);

            return back()->with('success', $Unit.' enviado. Los paquetes vinculados a un preregistro pasaron a IN_TRANSIT.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Crear un consolidado con un solo preregistro (envío de una sola caja).
     */
    public function createSingleFromPreregistration(Request $request, Preregistration $preregistration)
    {
        $serviceType = ServiceType::route($preregistration->service_type);
        $unit = ServiceType::consolidationNoun($serviceType);
        $data = $request->validate([
            'transport_number' => 'nullable|string|max:80',
        ]);
        $transport = strtoupper(trim((string) ($data['transport_number'] ?? '')));

        if ($preregistration->status !== 'RECEIVED_MIAMI') {
            return redirect()->route('preregistrations.show', $preregistration->id)
                ->with('error', 'Solo se puede crear un '.$unit.' unitario para preregistros en Miami (RECEIVED_MIAMI).');
        }
        if (ServiceType::isTbc($preregistration->service_type)) {
            return redirect()->route('preregistrations.show', $preregistration->id)
                ->with('error', 'Este paquete está TBC. Confirme si es aéreo o marítimo antes de meterlo en un saco.');
        }
        if ($preregistration->consolidationItem) {
            return redirect()->route('preregistrations.show', $preregistration->id)
                ->with('error', 'Este preregistro ya está en un '.$preregistration->consolidationItem->consolidation?->unitNoun().'.');
        }

        $consolidation = Consolidation::create([
            'code' => $this->consolidationService->generateCode($serviceType),
            'service_type' => $serviceType === ServiceType::SEA ? ServiceType::SEA : ServiceType::AIR,
            'transport_number' => $transport !== '' ? $transport : null,
            'status' => 'OPEN',
            'is_single' => true,
        ]);
        ConsolidationItem::create([
            'consolidation_id' => $consolidation->id,
            'preregistration_id' => $preregistration->id,
        ]);

        return redirect()->route('consolidations.label', $consolidation->id)
            ->with('success', $consolidation->unitNounTitle().' unitario creado (1 caja). Imprime la etiqueta y pégala.');
    }

    private function fillTrackingFromScanIfMissing(Preregistration $pre, string $code): void
    {
        if (filled($pre->tracking_external)) {
            return;
        }
        if (preg_match('/^\d{6}$/', $code)) {
            return;
        }

        $pre->tracking_external = $code;
        $pre->save();
    }

    private function codeAlreadyInConsolidation(Consolidation $consolidation, string $code): bool
    {
        $normalized = ConsolidationService::normalizeScanCode($code);
        if ($normalized === '') {
            return false;
        }

        return $consolidation->items()
            ->where(function ($query) use ($normalized) {
                $query->where('unmatched_code', $normalized)
                    ->orWhereHas('preregistration', function ($prereg) use ($normalized) {
                        $prereg->where(function ($inner) use ($normalized) {
                            $inner->where('warehouse_code', $normalized)
                                ->orWhere(function ($track) use ($normalized) {
                                    TrackingCode::constrainLookup($track, 'tracking_external', $normalized);
                                });
                        });
                    });
            })
            ->exists();
    }

    private function loadResolvedConsolidation(string $id): Consolidation
    {
        $consolidation = Consolidation::with(['items.preregistration'])->findOrFail($id);
        if ($this->consolidationService->resolveUnmatchedItems($consolidation) > 0) {
            $consolidation->load(['items.preregistration']);
        }

        return $consolidation;
    }

    private function unitNoun(?string $service, bool $plural = false): string
    {
        return ServiceType::consolidationNoun($service, $plural);
    }
}
