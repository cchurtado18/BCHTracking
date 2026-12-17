<?php

namespace App\Models;

use App\Support\ServiceType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Consolidation extends Model
{
    public const KIND_SACK = 'SACK';

    public const KIND_CONTAINER = 'CONTAINER';

    public const KIND_E_CONTAINER = 'E_CONTAINER';

    protected $fillable = ['code', 'service_type', 'kind', 'parent_id', 'is_receiving', 'status', 'is_auto', 'is_single', 'notes', 'sent_at', 'transport_number'];

    protected $casts = [
        'sent_at' => 'datetime',
        'is_auto' => 'boolean',
        'is_single' => 'boolean',
        'is_receiving' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (Consolidation $consolidation) {
            if (! filled($consolidation->kind)) {
                $consolidation->kind = ServiceType::route($consolidation->service_type) === ServiceType::SEA && ! $consolidation->parent_id
                    ? self::KIND_CONTAINER
                    : self::KIND_SACK;
            }
        });
    }

    public function items(): HasMany
    {
        return $this->hasMany(ConsolidationItem::class)->orderByDesc('id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('id');
    }

    /**
     * Enviados cuyo contenido ya se escaneó completo en Nicaragua (incluye sus E-containers).
     * No existe un estado guardado "RECEIVED": se deduce de los escaneos.
     */
    public function scopeReceivedInNic(Builder $query): Builder
    {
        return $query->where('consolidations.status', 'SENT')
            ->whereExists(fn ($q) => $this->familyItemsSubquery($q))
            ->whereNotExists(fn ($q) => $this->familyItemsSubquery($q)->whereNull('ci.scanned_at'));
    }

    /** Enviados que todavía tienen paquetes sin escanear en Nicaragua. */
    public function scopeInTransitToNic(Builder $query): Builder
    {
        return $query->where('consolidations.status', 'SENT')
            ->where(fn ($q) => $q
                ->whereNotExists(fn ($sub) => $this->familyItemsSubquery($sub))
                ->orWhereExists(fn ($sub) => $this->familyItemsSubquery($sub)->whereNull('ci.scanned_at')));
    }

    private function familyItemsSubquery($q)
    {
        return $q->selectRaw('1')
            ->from('consolidation_items as ci')
            ->join('consolidations as fam', 'fam.id', '=', 'ci.consolidation_id')
            ->whereNotNull('ci.preregistration_id')
            ->where(fn ($w) => $w->whereColumn('fam.id', 'consolidations.id')
                ->orWhereColumn('fam.parent_id', 'consolidations.id'));
    }

    public function isContainer(): bool
    {
        return $this->kind === self::KIND_CONTAINER;
    }

    public function isEContainer(): bool
    {
        return $this->kind === self::KIND_E_CONTAINER;
    }

    public function isChild(): bool
    {
        return $this->parent_id !== null;
    }

    public function acceptsItems(): bool
    {
        return $this->status === 'OPEN';
    }

    /** Número del E-container o saco dentro de su contenedor (1, 2, 3…). */
    public function childNumber(): ?int
    {
        if (! $this->parent_id) {
            return null;
        }

        return self::query()
            ->where('parent_id', $this->parent_id)
            ->where('kind', $this->kind)
            ->where('id', '<=', $this->id)
            ->count();
    }

    /** Nombre corto para operación: "E-Container #2", "Saco #1" o el código. */
    public function displayName(): string
    {
        $number = $this->childNumber();
        if ($number !== null) {
            return ($this->isEContainer() ? 'E-Container' : 'Saco').' #'.$number;
        }

        return $this->code;
    }

    public function unitNoun(bool $plural = false): string
    {
        if ($this->isEContainer()) {
            return $plural ? 'E-containers' : 'E-container';
        }
        if ($this->isChild()) {
            return $plural ? 'sacos' : 'saco';
        }

        return ServiceType::consolidationNoun($this->service_type, $plural);
    }

    public function unitNounTitle(bool $plural = false): string
    {
        if ($this->isEContainer()) {
            return $plural ? 'E-containers' : 'E-container';
        }
        if ($this->isChild()) {
            return $plural ? 'Sacos' : 'Saco';
        }

        return ServiceType::consolidationNounTitle($this->service_type, $plural);
    }

    public function transportNumberLabel(): string
    {
        return ServiceType::transportNumberLabel($this->service_type);
    }
}
