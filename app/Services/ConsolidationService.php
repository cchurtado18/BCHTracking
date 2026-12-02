<?php

namespace App\Services;

use App\Models\Consolidation;
use App\Models\ConsolidationItem;
use App\Models\Preregistration;
use App\Support\ServiceType;
use App\Support\TrackingCode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ConsolidationService
{
    public function __construct(protected WarehouseService $warehouseService)
    {
    }

    public const TARGET_AIR_SACK = 'AIR_SACK';

    public const TARGET_E_CONTAINER = 'E_CONTAINER';

    public const TARGET_LOOSE = 'LOOSE';

    /**
     * Mete un paquete aéreo de captura rápida en el saco aéreo marcado como abierto.
     * Sin saco abierto el paquete queda sin saco (los sacos se abren a mano).
     */
    public function addToOpenAirSack(Preregistration $package): ?Consolidation
    {
        if (ServiceType::isTbc($package->service_type)
            || ServiceType::route($package->service_type) !== ServiceType::AIR
            || ! in_array($package->status, ['PHOTO_PENDING', 'RECEIVED_MIAMI'], true)
            || $package->consolidationItem()->exists()) {
            return null;
        }

        return $this->withReceivingLock(function () use ($package) {
            $sack = $this->receivingAirSack(true);
            if (! $sack) {
                return null;
            }

            ConsolidationItem::create([
                'consolidation_id' => $sack->id,
                'preregistration_id' => $package->id,
            ]);

            return $sack;
        });
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withReceivingLock(callable $callback): mixed
    {
        return Cache::lock('receiving-virtuals', 10)->block(5, fn () => DB::transaction($callback));
    }

    /**
     * Saco aéreo que recibe: el abierto (solo hay uno). Si quedaran varios de antes, gana el marcado y luego el más nuevo.
     */
    public function receivingAirSack(bool $lock = false): ?Consolidation
    {
        return Consolidation::query()
            ->where('service_type', ServiceType::AIR)
            ->where('kind', Consolidation::KIND_SACK)
            ->whereNull('parent_id')
            ->where('status', 'OPEN')
            ->where('is_single', false)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->orderByDesc('is_receiving')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Saco aéreo o contenedor marítimo abierto (no unitario). Solo puede haber uno de cada uno.
     */
    public function openPrimaryFor(string $serviceType): ?Consolidation
    {
        $query = Consolidation::query()
            ->whereNull('parent_id')
            ->where('status', 'OPEN')
            ->where('is_single', false);

        if (ServiceType::route($serviceType) === ServiceType::SEA) {
            $query->where('kind', Consolidation::KIND_CONTAINER);
        } else {
            $query->where('kind', Consolidation::KIND_SACK)->where('service_type', ServiceType::AIR);
        }

        return $query->orderByDesc('id')->first();
    }

    public function assertCanOpenPrimary(string $serviceType): void
    {
        $open = $this->openPrimaryFor($serviceType);
        if ($open) {
            $noun = ServiceType::route($serviceType) === ServiceType::SEA ? 'contenedor marítimo' : 'saco aéreo';
            throw new \RuntimeException('Ya hay un '.$noun.' abierto: '.$open->code.'. Ciérrelo antes de abrir otro.');
        }
    }

    /**
     * Abre a mano un saco aéreo o contenedor marítimo (puede quedar vacío).
     * Solo uno abierto a la vez; el nuevo queda abierto para recibir.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function openPrimary(string $serviceType, array $attributes = []): Consolidation
    {
        $serviceType = ServiceType::route($serviceType) === ServiceType::SEA ? ServiceType::SEA : ServiceType::AIR;

        return $this->withReceivingLock(function () use ($serviceType, $attributes) {
            $this->assertCanOpenPrimary($serviceType);

            return Consolidation::create(array_merge(
                array_intersect_key($attributes, array_flip(['transport_number', 'notes'])),
                [
                    'code' => $this->generateCode($serviceType),
                    'service_type' => $serviceType,
                    'status' => 'OPEN',
                    'is_receiving' => true,
                ]
            ));
        });
    }

    /**
     * Contenedor marítimo que recibe: el abierto (solo hay uno).
     */
    public function receivingContainer(bool $lock = false): ?Consolidation
    {
        return Consolidation::query()
            ->where('kind', Consolidation::KIND_CONTAINER)
            ->where('status', 'OPEN')
            ->where('is_single', false)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->orderByDesc('is_receiving')
            ->orderByDesc('id')
            ->first();
    }

    public function receivingEContainer(?Consolidation $container, bool $lock = false): ?Consolidation
    {
        if (! $container) {
            return null;
        }

        return Consolidation::query()
            ->where('parent_id', $container->id)
            ->where('kind', Consolidation::KIND_E_CONTAINER)
            ->where('status', 'OPEN')
            ->where('is_receiving', true)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Destino de un paquete recibido según servicio y tipo de registro.
     *
     * @return array{target: ?Consolidation, type: string, container: ?Consolidation, error: ?string}
     */
    public function resolveReceiveTarget(string $route, string $receiveType, bool $lock = false): array
    {
        if ($route === ServiceType::AIR) {
            $sack = $this->receivingAirSack($lock);

            return [
                'target' => $sack,
                'type' => self::TARGET_AIR_SACK,
                'container' => null,
                'error' => $sack ? null : 'No hay saco aéreo abierto.',
            ];
        }

        $container = $this->receivingContainer($lock);
        if (! $container) {
            return [
                'target' => null,
                'type' => $receiveType === Preregistration::RECEIVE_PAQUETERIA ? self::TARGET_E_CONTAINER : self::TARGET_LOOSE,
                'container' => null,
                'error' => 'No hay contenedor marítimo abierto.',
            ];
        }

        if ($receiveType === Preregistration::RECEIVE_PAQUETERIA) {
            $eContainer = $this->receivingEContainer($container, $lock);

            return [
                'target' => $eContainer,
                'type' => self::TARGET_E_CONTAINER,
                'container' => $container,
                'error' => $eContainer ? null : $container->code.' no tiene E-container abierto.',
            ];
        }

        return [
            'target' => $container,
            'type' => self::TARGET_LOOSE,
            'container' => $container,
            'error' => null,
        ];
    }

    /**
     * Marca un virtual como el abierto para recibir y desmarca el anterior del mismo tipo.
     */
    public function markReceiving(Consolidation $consolidation): void
    {
        if ($consolidation->status !== 'OPEN') {
            throw new \RuntimeException('Solo se puede marcar como abierto un '.$consolidation->unitNoun().' que no esté cerrado ni enviado.');
        }
        if ($consolidation->is_single) {
            throw new \RuntimeException('Un '.$consolidation->unitNoun().' de una sola caja no puede ser el abierto para recibir.');
        }
        if ($consolidation->isChild() && ! $consolidation->isEContainer()) {
            throw new \RuntimeException('Solo los E-containers de un contenedor reciben paquetes automáticamente.');
        }

        $this->withReceivingLock(function () use ($consolidation) {
            $this->receivingScope($consolidation)
                ->where('id', '!=', $consolidation->id)
                ->update(['is_receiving' => false]);

            $consolidation->update(['is_receiving' => true]);
        });
    }

    /**
     * Cierra el virtual (ya no recibe) y crea el siguiente número abierto.
     */
    public function closeAndOpenNext(Consolidation $consolidation): Consolidation
    {
        if ($consolidation->status !== 'OPEN') {
            throw new \RuntimeException('Este '.$consolidation->unitNoun().' ya está cerrado o enviado.');
        }
        if ($consolidation->isChild() && ! $consolidation->isEContainer()) {
            throw new \RuntimeException('Los sacos dentro de un contenedor se cierran con el contenedor.');
        }
        if ($consolidation->isContainer()) {
            throw new \RuntimeException('El contenedor se cierra al enviarlo.');
        }

        return $this->withReceivingLock(function () use ($consolidation) {
            $wasReceiving = $consolidation->is_receiving;
            $consolidation->update(['status' => 'CLOSED', 'is_receiving' => false]);

            if ($consolidation->isEContainer()) {
                return $this->createChildRecord($consolidation->parent, Consolidation::KIND_E_CONTAINER, $wasReceiving);
            }

            $next = Consolidation::create([
                'code' => $this->generateCode($consolidation->service_type, $consolidation->kind),
                'service_type' => $consolidation->service_type,
                'kind' => $consolidation->kind,
                'status' => 'OPEN',
                'is_receiving' => $wasReceiving,
                'is_auto' => true,
            ]);

            if ($consolidation->isContainer()) {
                $hadReceivingEContainer = $consolidation->children()
                    ->where('kind', Consolidation::KIND_E_CONTAINER)
                    ->where('is_receiving', true)
                    ->exists();

                $consolidation->children()
                    ->where('status', 'OPEN')
                    ->update(['status' => 'CLOSED', 'is_receiving' => false]);

                if ($hadReceivingEContainer) {
                    $this->createChildRecord($next, Consolidation::KIND_E_CONTAINER, true);
                }
            }

            return $next;
        });
    }

    /**
     * Crea un E-container dentro de un contenedor marítimo (en el contenedor no hay sacos).
     * El primer E-container del contenedor queda abierto para recibir.
     */
    public function createChild(Consolidation $container, string $kind): Consolidation
    {
        if (! $container->isContainer()) {
            throw new \RuntimeException('Solo se pueden crear E-containers dentro de un contenedor.');
        }
        if ($container->status !== 'OPEN') {
            throw new \RuntimeException('El contenedor ya está cerrado o enviado.');
        }
        if ($kind !== Consolidation::KIND_E_CONTAINER) {
            throw new \RuntimeException('Dentro del contenedor solo van E-containers.');
        }

        return $this->withReceivingLock(function () use ($container, $kind) {
            $receiving = $kind === Consolidation::KIND_E_CONTAINER
                && ! $container->children()
                    ->where('kind', Consolidation::KIND_E_CONTAINER)
                    ->where('is_receiving', true)
                    ->exists();

            return $this->createChildRecord($container, $kind, $receiving);
        });
    }

    private function createChildRecord(Consolidation $container, string $kind, bool $receiving): Consolidation
    {
        return Consolidation::create([
            'code' => $this->generateCode($container->service_type, $kind),
            'service_type' => $container->service_type,
            'kind' => $kind,
            'parent_id' => $container->id,
            'status' => 'OPEN',
            'is_receiving' => $receiving,
            'is_auto' => true,
        ]);
    }

    private function receivingScope(Consolidation $consolidation)
    {
        $query = Consolidation::query()->where('is_receiving', true)->where('kind', $consolidation->kind);

        if ($consolidation->isEContainer()) {
            return $query->where('parent_id', $consolidation->parent_id);
        }

        return $query->whereNull('parent_id')->where('service_type', $consolidation->service_type);
    }

    /**
     * Mueve un paquete del contenedor (suelto o en otro saco / E-container) a este saco o E-container.
     */
    public function moveIntoChild(Consolidation $child, string $code): Preregistration
    {
        if (! $child->isChild()) {
            throw new \RuntimeException('Solo se puede mover a un saco o E-container que esté dentro de un contenedor.');
        }
        if ($child->status !== 'OPEN') {
            throw new \RuntimeException('El '.$child->unitNoun().' ya está cerrado o enviado.');
        }

        $normalized = self::normalizeScanCode($code);
        if ($normalized === '') {
            throw new \RuntimeException('Debe escanear un código.');
        }

        $item = ConsolidationItem::query()
            ->whereIn('consolidation_id', $this->familyIds($child->parent))
            ->whereNotNull('preregistration_id')
            ->whereHas('preregistration', function ($query) use ($normalized) {
                $query->where(function ($inner) use ($normalized) {
                    $inner->where('warehouse_code', $normalized)
                        ->orWhere(function ($track) use ($normalized) {
                            TrackingCode::constrainLookup($track, 'tracking_external', $normalized);
                        });
                });
            })
            ->orderByRaw('CASE WHEN consolidation_id = ? THEN 0 ELSE 1 END', [$child->parent_id])
            ->with('preregistration')
            ->first();

        if (! $item) {
            throw new \RuntimeException('El paquete '.$normalized.' no está en el contenedor '.$child->parent?->code.'.');
        }
        if ((int) $item->consolidation_id === (int) $child->id) {
            throw new \RuntimeException('El paquete '.$normalized.' ya está en este '.$child->unitNoun().'.');
        }

        $item->update(['consolidation_id' => $child->id]);

        return $item->preregistration;
    }

    /**
     * Contenido de un contenedor: bultos sueltos y cada saco / E-container con conteo y peso.
     *
     * @return array{loose: array{items: \Illuminate\Support\Collection, count: int, lbs: float}, children: array<int, array{model: Consolidation, items: \Illuminate\Support\Collection, count: int, lbs: float}>, total_count: int, total_lbs: float}
     */
    public function containerSummary(Consolidation $container): array
    {
        $container->loadMissing(['items.preregistration', 'children.items.preregistration']);

        $summarize = function ($items): array {
            $linked = $items->filter(fn (ConsolidationItem $item) => $item->preregistration !== null)->values();

            return [
                'items' => $linked,
                'count' => $linked->count(),
                'lbs' => round((float) $linked->sum(fn (ConsolidationItem $item) => (float) ($item->preregistration->verified_weight_lbs ?? $item->preregistration->intake_weight_lbs ?? 0)), 2),
            ];
        };

        $loose = $summarize($container->items);
        $children = $container->children->map(fn (Consolidation $child) => ['model' => $child] + $summarize($child->items))->all();

        return [
            'loose' => $loose,
            'children' => $children,
            'total_count' => $loose['count'] + array_sum(array_column($children, 'count')),
            'total_lbs' => round($loose['lbs'] + array_sum(array_column($children, 'lbs')), 2),
        ];
    }

    /**
     * IDs del virtual y de sus sacos / E-containers.
     *
     * @return array<int, int>
     */
    public function familyIds(Consolidation $consolidation): array
    {
        return array_merge(
            [(int) $consolidation->id],
            $consolidation->children()->pluck('id')->map(fn ($id) => (int) $id)->all()
        );
    }

    /**
     * Saca el paquete del saco aéreo en que está si ese saco sigue abierto.
     */
    public function releaseFromOpenAirSack(Preregistration $package): bool
    {
        $item = ConsolidationItem::query()
            ->where('preregistration_id', $package->id)
            ->whereHas('consolidation', fn ($q) => $q
                ->where('service_type', ServiceType::AIR)
                ->where('status', 'OPEN')
                ->where('is_single', false))
            ->first();

        if (! $item) {
            return false;
        }

        $item->delete();
        $package->unsetRelation('consolidationItem');

        return true;
    }

    /**
     * Código único: SAC-YYYYMM-0001 (saco), CNT-YYYYMM-0001 (contenedor) o ECN-YYYYMM-0001 (E-container).
     */
    public function generateCode(string $serviceType, ?string $kind = null): string
    {
        $kind ??= ServiceType::route($serviceType) === ServiceType::SEA
            ? Consolidation::KIND_CONTAINER
            : Consolidation::KIND_SACK;
        $prefix = match ($kind) {
            Consolidation::KIND_CONTAINER => 'CNT-',
            Consolidation::KIND_E_CONTAINER => 'ECN-',
            default => 'SAC-',
        }.now()->format('Ym').'-';

        $lastCode = Consolidation::where('code', 'like', $prefix.'%')
            ->orderBy('code', 'desc')
            ->value('code');

        if ($lastCode) {
            $lastNumber = (int) substr($lastCode, -4);
            $nextNumber = $lastNumber + 1;
        } else {
            $nextNumber = 1;
        }

        return $prefix.str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Send a consolidation (change status to SENT and update preregistrations)
     * 
     * @param Consolidation $consolidation
     * @return void
     * @throws \Exception
     */
    public function sendConsolidation(Consolidation $consolidation): void
    {
        if (! in_array($consolidation->status, ['OPEN', 'CLOSED'], true)) {
            throw new \Exception('Solo se pueden enviar consolidaciones abiertas o cerradas.');
        }
        if ($consolidation->isChild()) {
            throw new \Exception('Este '.$consolidation->unitNoun().' se envía junto con su contenedor '.$consolidation->parent?->code.'.');
        }

        DB::transaction(function () use ($consolidation) {
            $familyIds = $this->familyIds($consolidation);

            Consolidation::query()->whereIn('id', $familyIds)->update([
                'status' => 'SENT',
                'sent_at' => now(),
                'is_receiving' => false,
            ]);
            $consolidation->refresh();

            $preregistrationIds = ConsolidationItem::query()
                ->whereIn('consolidation_id', $familyIds)
                ->whereNotNull('preregistration_id')
                ->pluck('preregistration_id');

            Preregistration::query()
                ->whereIn('id', $preregistrationIds)
                ->where(function ($query) {
                    $query->whereNull('warehouse_code')->orWhere('warehouse_code', '');
                })
                ->get()
                ->each(fn (Preregistration $package) => $this->warehouseService->ensureWarehouseCode($package));

            DB::table('preregistrations')
                ->whereIn('id', $preregistrationIds)
                ->update(['status' => 'IN_TRANSIT']);
        });
    }

    /**
     * Get consolidation report data
     * 
     * @param Consolidation $consolidation
     * @return array
     */
    public function getReport(Consolidation $consolidation): array
    {
        $items = $consolidation->relationLoaded('items')
            ? $consolidation->items
            : $consolidation->items()->with('preregistration')->get();

        $linkedItems = $items->whereNotNull('preregistration_id');
        $unmatchedItems = $items->whereNull('preregistration_id');

        $totalItems = $items->count();
        $totalLbs = $linkedItems->sum(function ($item) {
            return $item->preregistration?->verified_weight_lbs
                ?? $item->preregistration?->intake_weight_lbs
                ?? 0;
        });
        $totalCubicFeet = $linkedItems->sum(
            fn ($item) => $item->preregistration?->cubic_feet ?? 0
        );
        $expectedPackages = $linkedItems
            ->groupBy(function ($item) {
                $package = $item->preregistration;

                return $package?->warehouse_code
                    ?: $package?->tracking_external
                    ?: 'item-'.$item->id;
            })
            ->sum(function ($group) {
                $declaredTotal = $group
                    ->max(fn ($item) => (int) ($item->preregistration?->bultos_total ?? 0));

                return max($declaredTotal, $group->count());
            }) + $unmatchedItems->count();
        $scannedCount = $linkedItems->whereNotNull('scanned_at')->count();
        $missingCount = $linkedItems->count() - $scannedCount;

        return [
            'total_items' => $totalItems,
            'expected_packages' => $expectedPackages,
            'total_lbs' => round($totalLbs, 2),
            'total_cubic_feet' => round($totalCubicFeet, 2),
            'scanned_count' => $scannedCount,
            'missing_count' => $missingCount,
            'unmatched_count' => $unmatchedItems->count(),
        ];
    }

    /**
     * Tracking / warehouse / código escaneado comparable: mayúsculas, sin espacios.
     */
    public static function normalizeScanCode(?string $code): string
    {
        return TrackingCode::compact($code);
    }

    public function packageMatchesCode(Preregistration $package, string $normalizedCode): bool
    {
        if ($normalizedCode === '') {
            return false;
        }

        return TrackingCode::matches($package->tracking_external, $normalizedCode)
            || TrackingCode::compact($package->warehouse_code) === TrackingCode::compact($normalizedCode);
    }

    /**
     * Enlaza códigos ya guardados en el saco cuando el preregistro ya existe
     * (o se creó antes de que el observer estuviera activo).
     */
    public function resolveUnmatchedItems(Consolidation $consolidation): int
    {
        $items = $consolidation->items()
            ->whereNull('preregistration_id')
            ->whereNotNull('unmatched_code')
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            return 0;
        }

        $resolved = 0;

        foreach ($items as $item) {
            $code = self::normalizeScanCode($item->unmatched_code);
            if ($code === '') {
                continue;
            }

            $package = $this->findPackageByScanCode($code, $consolidation->service_type, false);
            if ($package) {
                $this->attachPackageToUnmatchedItem($item, $package, $consolidation);
                $resolved++;

                continue;
            }

            $alreadyOnSack = $this->findPackageByScanCode($code, $consolidation->service_type, true);
            if ($alreadyOnSack && (int) $alreadyOnSack->consolidationItem?->consolidation_id === (int) $consolidation->id) {
                $item->delete();
                $resolved++;
            }
        }

        return $resolved;
    }

    /**
     * Si el paquete coincide con un código ya escaneado en un saco (sin preregistro),
     * lo enlaza para que el saco reconozca tracking y peso.
     */
    public function linkUnmatchedItemsFor(Preregistration $package): void
    {
        if ($package->consolidationItem()->exists()) {
            return;
        }

        if ($package->status === 'CANCELLED') {
            return;
        }
        if (ServiceType::isTbc($package->service_type)) {
            return;
        }

        $codes = collect(TrackingCode::lookupValues($package->tracking_external))
            ->push(TrackingCode::compact($package->warehouse_code))
            ->filter()
            ->unique()
            ->values();

        if ($codes->isEmpty()) {
            return;
        }

        $suffix = TrackingCode::uspsSuffixForLike($package->tracking_external);

        $item = ConsolidationItem::query()
            ->with('consolidation')
            ->whereNull('preregistration_id')
            ->where(function ($query) use ($codes, $suffix) {
                $query->whereIn('unmatched_code', $codes->all());
                if ($suffix !== null) {
                    $query->orWhere('unmatched_code', 'like', '%'.$suffix);
                }
            })
            ->orderBy('id')
            ->first();

        if (! $item) {
            return;
        }

        $sack = $item->consolidation;
        if ($sack && $package->service_type && ! ServiceType::matchesRoute($package->service_type, $sack->service_type)) {
            return;
        }

        $this->attachPackageToUnmatchedItem($item, $package, $sack);
    }

    public function findAvailableForScan(string $code, string $serviceType, bool $anyService = false): ?Preregistration
    {
        return $this->availablePackagesForScan($code, $serviceType, $anyService)->first();
    }

    /**
     * Paquetes de Miami que coinciden con el código y aún no están en un saco.
     * Varios bultos Drop Off comparten warehouse: cada uno entra por separado.
     *
     * @return \Illuminate\Support\Collection<int, Preregistration>
     */
    public function availablePackagesForScan(string $code, ?string $sackService, bool $anyService = false)
    {
        return $this->packagesMatchingScanCode($code, $sackService, false, $anyService, true);
    }

    /**
     * Vista previa para pistola: un solo código, sin cargar el inventario de Miami.
     *
     * @return array{found: bool, service_mismatch: bool, package: ?array<string, mixed>, available_count: int}
     */
    public function scanPreview(string $code, string $serviceType, int $claimed = 0): array
    {
        $normalized = self::normalizeScanCode($code);
        $empty = ['found' => false, 'service_mismatch' => false, 'package' => null, 'available_count' => 0];
        if ($normalized === '') {
            return $empty;
        }

        $any = $this->availablePackagesForScan($normalized, $serviceType, true);
        if ($any->isEmpty()) {
            return $empty;
        }

        $matching = $any->filter(function (Preregistration $package) use ($serviceType) {
            return ! ServiceType::isTbc($package->service_type)
                && (! $package->service_type || ServiceType::matchesRoute($package->service_type, $serviceType));
        })->values();

        if ($matching->isEmpty()) {
            $mismatch = $any->first();

            return [
                'found' => false,
                'service_mismatch' => true,
                'package' => $mismatch ? $this->packageScanPayload($mismatch, $any->count()) : null,
                'available_count' => 0,
            ];
        }

        $claimed = max(0, $claimed);
        $package = $matching->get($claimed);
        $count = $matching->count();

        return [
            'found' => $package !== null,
            'service_mismatch' => false,
            'package' => $package ? $this->packageScanPayload($package, $count) : null,
            'available_count' => $count,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function packageScanPayload(Preregistration $package, ?int $availableCount = null): array
    {
        return [
            'id' => $package->id,
            'tracking' => (string) ($package->tracking_external ?? ''),
            'warehouse' => (string) ($package->warehouse_code ?? ''),
            'label' => (string) ($package->label_name ?? ''),
            'service_type' => $package->service_type,
            'weight_lbs' => round((float) ($package->verified_weight_lbs ?? $package->intake_weight_lbs ?? 0), 2),
            'incomplete' => $package->status === 'PHOTO_PENDING',
            'bulto_caption' => $package->bultoCaption(),
            'available_count' => $availableCount ?? 1,
        ];
    }

    private function attachPackageToUnmatchedItem(ConsolidationItem $item, Preregistration $package, ?Consolidation $sack): void
    {
        $this->warehouseService->ensureWarehouseCode($package);

        $item->update([
            'preregistration_id' => $package->id,
        ]);

        if ($sack?->status === 'SENT' && in_array($package->status, ['RECEIVED_MIAMI', 'PHOTO_PENDING'], true)) {
            $package->update(['status' => 'IN_TRANSIT']);
        }
    }

    /**
     * @param  bool  $alreadyInSack  Si true, busca paquetes que ya tienen ítem de consolidación.
     */
    private function findPackageByScanCode(
        string $code,
        ?string $sackService,
        bool $alreadyInSack,
        bool $anyService = false,
        bool $miamiOnly = false
    ): ?Preregistration {
        return $this->packagesMatchingScanCode($code, $sackService, $alreadyInSack, $anyService, $miamiOnly)->first();
    }

    /**
     * @return \Illuminate\Support\Collection<int, Preregistration>
     */
    private function packagesMatchingScanCode(
        string $code,
        ?string $sackService,
        bool $alreadyInSack,
        bool $anyService = false,
        bool $miamiOnly = false
    ) {
        $normalized = self::normalizeScanCode($code);
        if ($normalized === '') {
            return collect();
        }

        $candidates = $this->candidatesByExactScanCode($normalized);
        if ($candidates->isEmpty()) {
            return collect();
        }

        $candidates->load('consolidationItem');

        return $candidates
            ->filter(function (Preregistration $package) use ($normalized, $sackService, $anyService, $alreadyInSack, $miamiOnly) {
                if ($package->status === 'CANCELLED') {
                    return false;
                }
                if (ServiceType::isTbc($package->service_type) && ! $anyService) {
                    return false;
                }
                if ($miamiOnly && ! in_array($package->status, ['RECEIVED_MIAMI', 'PHOTO_PENDING'], true)) {
                    return false;
                }

                $inSack = $package->relationLoaded('consolidationItem')
                    ? $package->consolidationItem !== null
                    : $package->consolidationItem()->exists();

                if ($alreadyInSack !== $inSack) {
                    return false;
                }

                if (! $anyService && $package->service_type && $sackService && ! ServiceType::matchesRoute($package->service_type, $sackService)) {
                    return false;
                }

                return $this->packageMatchesCode($package, $normalized);
            })
            ->sortBy([
                fn (Preregistration $package) => (int) ($package->bulto_index ?? 999),
                fn (Preregistration $package) => (int) $package->id,
            ])
            ->values();
    }

    /**
     * Dos búsquedas por índice (tracking o warehouse). Un código inexistente sale al instante.
     *
     * @return \Illuminate\Support\Collection<int, Preregistration>
     */
    private function candidatesByExactScanCode(string $normalized)
    {
        $byTracking = Preregistration::query()
            ->where(function ($query) use ($normalized) {
                TrackingCode::constrainLookup($query, 'tracking_external', $normalized);
            })
            ->orderBy('id')
            ->get();

        $byWarehouse = Preregistration::query()
            ->where('warehouse_code', $normalized)
            ->orderBy('id')
            ->get();

        return $byTracking
            ->concat($byWarehouse)
            ->unique('id')
            ->values();
    }
}

