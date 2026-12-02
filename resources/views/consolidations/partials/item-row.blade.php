{{-- Una fila de paquete dentro de un saco, E-container o contenedor. Espera $item, $owner (saco dueño) y $canRemove. --}}
@php
    $pre = $item->preregistration;
    $owner = $owner ?? $item->consolidation;
    $ownerNoun = $owner?->unitNoun() ?? 'saco';
@endphp
<div class="cv-row {{ $item->scanned_at ? 'is-scanned' : '' }} {{ $pre ? '' : 'is-orphan' }}">
    <div class="cv-row-main">
        @if($pre)
            <a href="{{ route('preregistrations.show', $pre->id) }}" class="cv-row-code">{{ $pre->tracking_external ?: $pre->warehouse_code ?: '—' }}</a>
            <span class="cv-row-sub">
                {{ $pre->warehouse_code && $pre->tracking_external ? $pre->warehouse_code.' · ' : '' }}{{ $pre->label_name && $pre->label_name !== '[PENDIENTE]' ? $pre->label_name : 'Sin cliente' }}{{ $pre->bultoCaption() ? ' · '.$pre->bultoCaption() : '' }}
            </span>
            @if($pre->status === 'PHOTO_PENDING' || $item->scanned_at || $pre->registered_in_nic)
                <span class="cv-row-tags">
                    @if($pre->status === 'PHOTO_PENDING')<span class="cv-tag cv-tag--warn">Datos pendientes</span>@endif
                    @if($item->scanned_at)<span class="cv-tag cv-tag--ok">✓ Recibido en destino</span>@endif
                    @if($pre->registered_in_nic)<span class="cv-tag">Registrado en Nicaragua</span>@endif
                </span>
            @endif
        @else
            <span class="cv-row-code">{{ $item->unmatched_code }}</span>
            <span class="cv-row-sub">Sin preregistro · solo código</span>
        @endif
    </div>
    @if($pre)
        <span class="cv-row-lbs">{{ number_format((float) ($pre->verified_weight_lbs ?? $pre->intake_weight_lbs ?? 0), 2) }} lb</span>
    @endif
    @if($canRemove && $owner && $owner->status === 'OPEN')
        <form action="{{ route('consolidations.items.destroy', [$owner->id, $item->id]) }}" method="POST" onsubmit="return confirm('¿Quitar este paquete del {{ $ownerNoun }}?');">
            @csrf
            @method('DELETE')
            <button type="submit" class="cv-row-remove" title="Quitar del {{ $ownerNoun }}">Quitar</button>
        </form>
    @endif
</div>
