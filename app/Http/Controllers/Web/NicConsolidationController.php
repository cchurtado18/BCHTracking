<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Consolidation;
use App\Models\ConsolidationItem;
use App\Models\Preregistration;
use App\Services\PreregistrationAdminResetService;
use App\Support\TrackingCode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NicConsolidationController extends Controller
{
    public function index(Request $request)
    {
        // Escaneo por código de consolidación: pistola envía código + Enter y redirigimos
        if ($request->filled('saco_code')) {
            $code = trim((string) $request->input('saco_code'));
            $consolidation = Consolidation::where('code', $code)->where('status', 'SENT')->first();
            if ($consolidation) {
                return redirect()->route('nic-consolidations.show', $consolidation->parent_id ?: $consolidation->id);
            }

            return redirect()->route('nic-consolidations.index')
                ->with('error', 'Código de saco o contenedor no encontrado o no está enviado.')
                ->withInput($request->only('service_type'));
        }

        $query = Consolidation::withCount('items')
            ->whereNull('parent_id')
            ->where('status', 'SENT');

        if ($request->filled('service_type')) {
            $query->where('service_type', $request->service_type);
        }

        $consolidations = $query->orderBy('sent_at', 'desc')->paginate(15)->withQueryString();
        $childItemCounts = ConsolidationItem::query()
            ->join('consolidations', 'consolidations.id', '=', 'consolidation_items.consolidation_id')
            ->whereIn('consolidations.parent_id', $consolidations->getCollection()->pluck('id'))
            ->selectRaw('consolidations.parent_id as parent_id, COUNT(*) as total')
            ->groupBy('consolidations.parent_id')
            ->pluck('total', 'parent_id');
        $consolidations->getCollection()->each(function (Consolidation $consolidation) use ($childItemCounts) {
            $consolidation->items_count = (int) $consolidation->items_count + (int) ($childItemCounts[$consolidation->id] ?? 0);
        });

        // Estadísticas con los mismos filtros (sacos enviados)
        $statsQuery = Consolidation::where('status', 'SENT');
        if ($request->filled('service_type')) {
            $statsQuery->where('service_type', $request->service_type);
        }
        $statsTotal = (clone $statsQuery)->whereNull('parent_id')->count();
        $statsAir = (clone $statsQuery)->whereNull('parent_id')->where('service_type', 'AIR')->count();
        $statsSea = (clone $statsQuery)->whereNull('parent_id')->where('service_type', 'SEA')->count();
        $statsTotalItems = ConsolidationItem::query()
            ->whereIn('consolidation_id', (clone $statsQuery)->select('id'))
            ->count();

        return view('nic-consolidations.index', compact('consolidations', 'statsTotal', 'statsAir', 'statsSea', 'statsTotalItems'));
    }

    public function show(string $id)
    {
        $consolidation = Consolidation::findOrFail($id);
        if ($consolidation->parent_id) {
            return redirect()->route('nic-consolidations.show', $consolidation->parent_id);
        }

        if ($consolidation->status !== 'SENT') {
            return redirect()->route('nic-consolidations.index')
                ->with('error', 'Solo se pueden escanear '.$consolidation->unitNoun(true).' enviados.');
        }

        $items = ConsolidationItem::query()
            ->with('preregistration')
            ->whereIn('consolidation_id', $this->familyIds($consolidation))
            ->orderByDesc('id')
            ->get();
        $receivableItems = $items->whereNotNull('preregistration_id')->values();
        $unmatchedItems = $items->whereNull('preregistration_id')->values();

        $totalItems = $receivableItems->count();
        $scannedItems = $receivableItems->whereNotNull('scanned_at')->values();
        $missingItems = $receivableItems->whereNull('scanned_at')->values();
        $scannedCount = $scannedItems->count();
        $missingCount = $missingItems->count();
        $scannedLbsTotal = $scannedItems->sum(fn (ConsolidationItem $i) => $this->preregistrationWeightLbs($i->preregistration));

        return view('nic-consolidations.show', compact(
            'consolidation',
            'totalItems',
            'scannedCount',
            'missingCount',
            'scannedItems',
            'missingItems',
            'unmatchedItems',
            'scannedLbsTotal',
        ));
    }

    public function scan(Request $request, string $id)
    {
        $consolidation = Consolidation::query()->findOrFail($id);
        if ($consolidation->parent_id) {
            $consolidation = Consolidation::query()->findOrFail($consolidation->parent_id);
        }
        $familyIds = $this->familyIds($consolidation);
        $wantsJson = $request->expectsJson() || $request->ajax();

        if ($consolidation->status !== 'SENT') {
            if ($wantsJson) {
                return response()->json(['success' => false, 'message' => 'Solo se pueden escanear '.$consolidation->unitNoun(true).' enviados.'], 422);
            }

            return back()->with('error', 'Solo se pueden escanear '.$consolidation->unitNoun(true).' enviados.');
        }

        $request->validate(['code' => 'required|string|max:100']);
        $code = TrackingCode::compact($request->input('code'));

        $isSixDigits = preg_match('/^\d{6}$/', $code);
        // Mismo warehouse puede tener varios bultos (dropoff): buscar el siguiente ítem no escaneado en orden (bulto 1, 2, 3…)
        $matchingPreregIds = $isSixDigits
            ? Preregistration::where('warehouse_code', $code)->pluck('id')->toArray()
            : Preregistration::query()
                ->where(function ($query) use ($code) {
                    TrackingCode::constrainLookup($query, 'tracking_external', $code);
                })
                ->pluck('id')
                ->all();

        $matchingPreregIds = array_filter($matchingPreregIds);
        if (empty($matchingPreregIds)) {
            $registerUrl = route('nic-consolidations.register-arrived', [
                'id' => $consolidation->id,
                'tracking' => $isSixDigits ? null : $code,
            ]);
            if ($wantsJson) {
                return response()->json([
                    'success' => false,
                    'message' => 'Código no encontrado.',
                    'register_url' => $registerUrl,
                ], 422);
            }

            return back()->with('error', 'Código no encontrado.')->with('register_url', $registerUrl);
        }

        // Siguiente ítem del saco con este código que aún no se ha escaneado, ordenado por bulto_index para no perder orden
        $item = ConsolidationItem::whereIn('consolidation_id', $familyIds)
            ->whereIn('preregistration_id', $matchingPreregIds)
            ->whereNull('scanned_at')
            ->join('preregistrations', 'preregistrations.id', '=', 'consolidation_items.preregistration_id')
            ->orderByRaw('COALESCE(preregistrations.bulto_index, 999) ASC')
            ->select('consolidation_items.*')
            ->first();

        if (! $item) {
            $anyInSack = ConsolidationItem::whereIn('consolidation_id', $familyIds)
                ->whereIn('preregistration_id', $matchingPreregIds)
                ->exists();
            if ($anyInSack) {
                $message = 'Todos los paquetes con este código ya fueron escaneados.';
                if ($wantsJson) {
                    return response()->json(['success' => false, 'message' => $message], 422);
                }

                return back()->with('warning', $message);
            }

            [$message, $attach] = $this->attachOffer($consolidation, $matchingPreregIds);
            if ($wantsJson) {
                return response()->json(['success' => false, 'message' => $message, 'attach' => $attach], 422);
            }

            return back()->with('error', $message)->with('attach_offer', $attach);
        }

        $preregistration = $item->preregistration ?? Preregistration::find($item->preregistration_id);
        if (! \App\Support\ServiceType::matchesRoute($preregistration->service_type, $consolidation->service_type)) {
            $pkg = \App\Support\ServiceType::routeLabelLower($preregistration->service_type);
            $unitRoute = \App\Support\ServiceType::routeLabelLower($consolidation->service_type);
            $unit = $consolidation->unitNoun();
            $msg = "El paquete es {$pkg} y el {$unit} es {$unitRoute}. Use el {$unit} correcto o corrija el tipo de servicio del preregistro.";
            if ($wantsJson) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }
        if ($preregistration->status !== 'IN_TRANSIT') {
            if ($wantsJson) {
                return response()->json(['success' => false, 'message' => 'El paquete no está en tránsito.'], 422);
            }

            return back()->with('error', 'El paquete no está en tránsito.');
        }

        $item->update(['scanned_at' => now()]);
        $preregistration->update([
            'status' => 'IN_WAREHOUSE_NIC',
            'received_nic_at' => now(),
        ]);

        $bultoInfo = ($preregistration->bultos_total && $preregistration->bultos_total > 1)
            ? ' (bulto '.$preregistration->bulto_index.' de '.$preregistration->bultos_total.')'
            : '';
        $message = 'Paquete escaneado: '.$preregistration->label_name.$bultoInfo;

        if ($request->expectsJson() || $request->ajax()) {
            $receivableQuery = ConsolidationItem::query()
                ->whereIn('consolidation_id', $familyIds)
                ->whereNotNull('preregistration_id');
            $totalItems = (clone $receivableQuery)->count();
            $scannedCount = (clone $receivableQuery)->whereNotNull('scanned_at')->count();
            $missingCount = $totalItems - $scannedCount;
            $scannedCode = $preregistration->warehouse_code ?? $preregistration->tracking_external ?? $code;
            $scannedRowHtml = view('nic-consolidations.partials.scanned-row', [
                'item' => $item->loadMissing('preregistration'),
            ])->render();

            $scannedLbsTotal = ConsolidationItem::query()
                ->whereIn('consolidation_items.consolidation_id', $familyIds)
                ->whereNotNull('consolidation_items.preregistration_id')
                ->whereNotNull('consolidation_items.scanned_at')
                ->join('preregistrations', 'preregistrations.id', '=', 'consolidation_items.preregistration_id')
                ->whereNull('preregistrations.deleted_at')
                ->selectRaw('COALESCE(SUM(COALESCE(preregistrations.verified_weight_lbs, preregistrations.intake_weight_lbs, 0)), 0) as lbs_total')
                ->value('lbs_total');

            return response()->json([
                'success' => true,
                'message' => $message,
                'scanned_code' => $scannedCode,
                'scanned_count' => $scannedCount,
                'missing_count' => $missingCount,
                'total_items' => $totalItems,
                'scanned_lbs_total' => round((float) $scannedLbsTotal, 1),
                'scanned_row_html' => $scannedRowHtml,
            ]);
        }

        return redirect()->route('nic-consolidations.show', $consolidation->id)
            ->with('success', $message);
    }

    /**
     * Paquetes marcados en el saco enviado que no llegaron: vuelven a Recibido en Miami y salen del saco.
     */
    public function returnMissing(Request $request, string $id, PreregistrationAdminResetService $resetService)
    {
        $consolidation = Consolidation::query()->findOrFail($id);
        if ($consolidation->parent_id) {
            $consolidation = Consolidation::query()->findOrFail($consolidation->parent_id);
        }
        $back = redirect()->route('nic-consolidations.show', $consolidation->id);

        $data = $request->validate([
            'preregistration_ids' => 'required|array|min:1',
            'preregistration_ids.*' => 'integer',
            'return_reason' => 'nullable|string|max:2000',
        ], [
            'preregistration_ids.required' => 'Indique el paquete que no llegó.',
        ]);
        $reason = trim((string) ($data['return_reason'] ?? ''))
            ?: 'No llegó en el '.$consolidation->unitNoun().' '.$consolidation->code.' (marcado en Nicaragua).';

        if ($consolidation->status !== 'SENT') {
            return $back->with('error', 'Solo aplica a '.$consolidation->unitNoun(true).' enviados.');
        }

        $items = ConsolidationItem::query()
            ->with('preregistration')
            ->whereIn('consolidation_id', $this->familyIds($consolidation))
            ->whereIn('preregistration_id', $data['preregistration_ids'])
            ->whereNull('scanned_at')
            ->get();

        $returned = [];
        $errors = [];
        foreach ($items as $item) {
            $package = $item->preregistration;
            $code = $package->warehouse_code ?: $package->tracking_external;
            if ($package->status !== 'IN_TRANSIT') {
                $errors[] = $code.': no está en tránsito.';

                continue;
            }
            try {
                $resetService->resetToMiami($package, $reason);
                $returned[] = $code;
            } catch (\InvalidArgumentException $e) {
                $errors[] = $code.': '.$e->getMessage();
            }
        }

        if ($returned === [] && $errors === []) {
            return $back->with('error', 'Ninguno de los paquetes marcados está pendiente en este '.$consolidation->unitNoun().'.');
        }
        if ($returned !== []) {
            $back->with('success', count($returned).' '.(count($returned) === 1 ? 'paquete regresado' : 'paquetes regresados')
                .' a Recibido en Miami y quitados de este '.$consolidation->unitNoun().': '.implode(', ', $returned).'.');
        }
        if ($errors !== []) {
            $back->with('error', 'No se pudieron regresar: '.implode(' ', $errors));
        }

        return $back;
    }

    /**
     * Paquete que existe en el sistema pero no vino en un saco enviado: se puede agregar a este como llegado.
     */
    public function attachExisting(Request $request, string $id)
    {
        $consolidation = Consolidation::query()->findOrFail($id);
        if ($consolidation->parent_id) {
            $consolidation = Consolidation::query()->findOrFail($consolidation->parent_id);
        }
        $data = $request->validate(['preregistration_id' => 'required|integer']);
        $back = redirect()->route('nic-consolidations.show', $consolidation->id);

        if ($consolidation->status !== 'SENT') {
            return $back->with('error', 'Solo se pueden recibir paquetes en '.$consolidation->unitNoun(true).' enviados.');
        }

        $preregistration = Preregistration::query()->findOrFail($data['preregistration_id']);
        $problem = $this->attachProblem($consolidation, $preregistration);
        if ($problem) {
            return $back->with('error', $problem);
        }

        DB::transaction(function () use ($consolidation, $preregistration) {
            $item = ConsolidationItem::query()->where('preregistration_id', $preregistration->id)->lockForUpdate()->first();
            if ($item) {
                $item->update(['consolidation_id' => $consolidation->id, 'scanned_at' => now()]);
            } else {
                ConsolidationItem::create([
                    'consolidation_id' => $consolidation->id,
                    'preregistration_id' => $preregistration->id,
                    'scanned_at' => now(),
                ]);
            }
            $preregistration->update([
                'status' => 'IN_WAREHOUSE_NIC',
                'received_nic_at' => now(),
            ]);
        });

        $code = $preregistration->warehouse_code ?: $preregistration->tracking_external;

        return $back->with('success', 'Paquete '.$code.' ('.$preregistration->label_name.') agregado a este '.$consolidation->unitNoun().' y recibido en Nicaragua.');
    }

    /**
     * @param  array<int, int>  $preregistrationIds
     * @return array{0: string, 1: array<string, mixed>|null}
     */
    private function attachOffer(Consolidation $consolidation, array $preregistrationIds): array
    {
        $candidates = Preregistration::query()
            ->with('consolidationItem.consolidation')
            ->whereIn('id', $preregistrationIds)
            ->orderByRaw('COALESCE(bulto_index, 999) ASC')
            ->get();

        $firstProblem = null;
        foreach ($candidates as $candidate) {
            $problem = $this->attachProblem($consolidation, $candidate);
            if ($problem === null) {
                $code = $candidate->warehouse_code ?: $candidate->tracking_external;

                return [
                    'El paquete '.$code.' ('.$candidate->label_name.') está en el sistema pero no vino en este '.$consolidation->unitNoun().'.',
                    [
                        'url' => route('nic-consolidations.attach-existing', $consolidation->id),
                        'preregistration_id' => $candidate->id,
                        'label' => 'Agregar '.$code.' a este '.$consolidation->unitNoun().' como llegado',
                    ],
                ];
            }
            $firstProblem ??= $problem;
        }

        return [$firstProblem ?? 'El paquete no pertenece a este '.$consolidation->unitNoun().'.', null];
    }

    private function attachProblem(Consolidation $consolidation, Preregistration $preregistration): ?string
    {
        $current = $preregistration->consolidationItem?->consolidation;
        if ($current && in_array((int) $current->id, $this->familyIds($consolidation), true)) {
            return 'El paquete ya está en este '.$consolidation->unitNoun().'.';
        }
        if ($current && ! in_array($current->status, ['OPEN', 'CLOSED'], true)) {
            return 'El paquete pertenece al '.$current->unitNoun().' '.$current->code.', no a este.';
        }
        if ($preregistration->status === 'PHOTO_PENDING') {
            return 'El paquete está en el sistema pero le faltan datos (pendiente por completar). Complételo antes de recibirlo.';
        }
        if (! in_array($preregistration->status, ['RECEIVED_MIAMI', 'IN_TRANSIT'], true)) {
            return 'El paquete ya fue recibido o entregado (estado: '.$preregistration->status.').';
        }
        if (! \App\Support\ServiceType::matchesRoute($preregistration->service_type, $consolidation->service_type)) {
            return 'El paquete es '.\App\Support\ServiceType::routeLabelLower($preregistration->service_type)
                .' y este '.$consolidation->unitNoun().' es '.\App\Support\ServiceType::routeLabelLower($consolidation->service_type).'.';
        }

        return null;
    }

    /**
     * @return array<int, int>
     */
    private function familyIds(Consolidation $consolidation): array
    {
        return Consolidation::query()
            ->where('id', $consolidation->id)
            ->orWhere('parent_id', $consolidation->id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function preregistrationWeightLbs(?Preregistration $p): float
    {
        if ($p === null) {
            return 0.0;
        }

        return (float) ($p->verified_weight_lbs ?? $p->intake_weight_lbs ?? 0);
    }
}
