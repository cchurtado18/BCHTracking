<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Schema;

class Preregistration extends Model
{
    use SoftDeletes;

    /** @var bool|null Cache: tabla preregistration_photos tiene columna sort_order */
    protected static ?bool $preregistrationPhotosHasSortOrder = null;

    public const RECEIVE_PAQUETERIA = 'PAQUETERIA';

    /** Ya no se ofrece al recibir; se conserva por registros anteriores. */
    public const RECEIVE_CAJA_COURIER = 'CAJA_COURIER';

    public const RECEIVE_DROPOFF = 'DROPOFF';

    protected $fillable = [
        'intake_type',
        'receive_type',
        'tracking_external',
        'warehouse_code',
        'label_name',
        'service_type',
        'intake_weight_lbs',
        'dimension',
        'description',
        'bulto_index',
        'bultos_total',
        'status',
        'received_nic_at',
        'registered_in_nic',
        'miami_received_notified_at',
        'agency_id',
        'agency_client_id',
        'receipt_note_id',
        'assignment_status',
        'holding_reason',
        'verified_weight_lbs',
        'ready_at',
        'ready_notified_at',
        'label_print_count',
        'label_last_printed_at',
    ];

    /**
     * Pies cúbicos calculados desde dimensión (L x W x H en pulgadas) / 1728.
     * Ej: "10 x 8 x 5" → (10*8*5)/1728 ≈ 0.23
     */
    public function getCubicFeetAttribute(): ?float
    {
        $dim = $this->attributes['dimension'] ?? $this->dimension ?? null;
        if (empty($dim) || ! is_string($dim)) {
            return null;
        }
        $parsed = self::parseDimensionToInches($dim);
        if ($parsed === null) {
            return null;
        }

        return round(($parsed[0] * $parsed[1] * $parsed[2]) / 1728, 4);
    }

    /**
     * Parsea una cadena de dimensión (ej. "10 x 8 x 5", "10x8x5 in") y devuelve [L, W, H] en pulgadas o null.
     */
    public static function parseDimensionToInches(?string $dimension): ?array
    {
        if (empty($dimension) || ! is_string($dimension)) {
            return null;
        }
        $dimension = preg_replace('/\s*in\.?\s*$/i', '', trim($dimension));
        if (preg_match_all('/\d+(?:\.\d+)?/', $dimension, $m) && count($m[0]) >= 3) {
            $nums = array_map('floatval', array_slice($m[0], 0, 3));
            if ($nums[0] > 0 && $nums[1] > 0 && $nums[2] > 0) {
                return $nums;
            }
        }

        return null;
    }

    /**
     * Texto de preregistro: siempre mayúsculas (nombres con tilde incluidos).
     */
    public static function toUpper(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        return mb_strtoupper($trimmed, 'UTF-8');
    }

    public static function normalizeTrackingExternal(?string $value): ?string
    {
        $normalized = \App\Support\TrackingCode::canonical($value);

        return $normalized === '' ? null : $normalized;
    }

    protected function setTrackingExternalAttribute(?string $value): void
    {
        $this->attributes['tracking_external'] = self::normalizeTrackingExternal($value);
    }

    protected function getTrackingExternalAttribute(?string $value): ?string
    {
        return self::normalizeTrackingExternal($value);
    }

    protected function setLabelNameAttribute(?string $value): void
    {
        $this->attributes['label_name'] = self::toUpper($value);
    }

    protected function getLabelNameAttribute(?string $value): ?string
    {
        return self::toUpper($value);
    }

    protected function setDimensionAttribute(?string $value): void
    {
        $this->attributes['dimension'] = self::toUpper($value);
    }

    protected function getDimensionAttribute(?string $value): ?string
    {
        return self::toUpper($value);
    }

    protected function setDescriptionAttribute(?string $value): void
    {
        $this->attributes['description'] = self::toUpper($value);
    }

    protected function getDescriptionAttribute(?string $value): ?string
    {
        return self::toUpper($value);
    }

    protected $casts = [
        'intake_weight_lbs' => 'decimal:2',
        'verified_weight_lbs' => 'decimal:2',
        'received_nic_at' => 'datetime',
        'registered_in_nic' => 'boolean',
        'miami_received_notified_at' => 'datetime',
        'ready_at' => 'datetime',
        'ready_notified_at' => 'datetime',
        'label_last_printed_at' => 'datetime',
        'label_print_count' => 'integer',
        'bulto_index' => 'integer',
        'bultos_total' => 'integer',
    ];

    public function photos(): HasMany
    {
        $relation = $this->hasMany(PreregistrationPhoto::class);
        if (static::$preregistrationPhotosHasSortOrder === null) {
            static::$preregistrationPhotosHasSortOrder = Schema::hasColumn('preregistration_photos', 'sort_order');
        }
        if (static::$preregistrationPhotosHasSortOrder) {
            $relation->orderBy('sort_order')->orderBy('id');
        } else {
            $relation->orderBy('id');
        }

        return $relation;
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    /**
     * Cuenta a facturar del paquete. Un paquete colgado en SkyLink One
     * con el nombre de un cliente propio se cobra a ese cliente, no a SLO.
     *
     * @param  array<string, Agency>|null  $sloClientsByName
     */
    public function billToAgency(?array $sloClientsByName = null): ?Agency
    {
        $this->loadMissing(['agency.parent.parent.parent']);
        $agency = $this->agency;
        if (! $agency) {
            return null;
        }

        $billTo = $agency->commercialBillTo();
        $inSloNetwork = $billTo->isRootAccount()
            || $billTo->isDirectClient()
            || $agency->isSkyLinkOne();
        if ($inSloNetwork) {
            $sloClientsByName ??= Agency::sloDirectClientsKeyedByName();
            $match = $sloClientsByName[Agency::normalizePersonNameForMatch($this->label_name)] ?? null;
            if ($match instanceof Agency) {
                return $match;
            }
        }

        return $billTo->canonicalInvoiceBillTo();
    }

    public function agencyClient(): BelongsTo
    {
        return $this->belongsTo(AgencyClient::class);
    }

    public function receiptNote(): BelongsTo
    {
        return $this->belongsTo(ReceiptNote::class);
    }

    public function consolidationItem(): HasOne
    {
        return $this->hasOne(ConsolidationItem::class);
    }

    public function delivery(): HasOne
    {
        return $this->hasOne(Delivery::class);
    }

    public function prealert(): HasOne
    {
        return $this->hasOne(Prealert::class);
    }

    public function usesControlWarehouseLabel(): bool
    {
        return $this->status === 'PHOTO_PENDING' && filled($this->warehouse_code);
    }

    public function isDropoffGroup(): bool
    {
        return $this->intake_type === 'DROP_OFF'
            && filled($this->warehouse_code)
            && (int) $this->bultos_total > 1;
    }

    public function bultoCaption(): ?string
    {
        $total = (int) $this->bultos_total;
        if ($total < 2) {
            return null;
        }

        return 'Bulto '.((int) ($this->bulto_index ?: 1)).' de '.$total;
    }

    /**
     * Índice del siguiente bulto que falta en este Drop Off, o null si ya está completo.
     */
    public function nextMissingDropoffIndex(): ?int
    {
        if (! $this->isDropoffGroup()) {
            return null;
        }

        $total = (int) $this->bultos_total;
        $existing = $this->dropoffGroupQuery()
            ->pluck('bulto_index')
            ->map(fn ($index) => (int) $index)
            ->all();
        $existing = array_flip($existing);
        for ($i = 1; $i <= $total; $i++) {
            if (! isset($existing[$i])) {
                return $i;
            }
        }

        return null;
    }

    public function dropoffGroupMembers()
    {
        if (! $this->isDropoffGroup()) {
            return collect();
        }

        return $this->dropoffGroupQuery()
            ->orderBy('bulto_index')
            ->orderBy('id')
            ->get();
    }

    private function dropoffGroupQuery()
    {
        return static::query()
            ->where('intake_type', 'DROP_OFF')
            ->where('warehouse_code', $this->warehouse_code);
    }

    /**
     * Capturas pendientes pueden quedarse sin fotos.
     * Un paquete ya completo debe conservar al menos una foto de respaldo.
     */
    public function canDeleteSavedPhotos(): bool
    {
        if ($this->status === 'PHOTO_PENDING') {
            return true;
        }

        $count = $this->relationLoaded('photos')
            ? $this->photos->count()
            : $this->photos()->count();

        return $count > 1;
    }

    public function warehousePrintUrl(): string
    {
        if ($this->usesControlWarehouseLabel()) {
            return route('preregistrations.control-label', $this->id);
        }

        return route('preregistrations.label', $this->id);
    }
}
