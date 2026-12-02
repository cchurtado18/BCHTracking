@extends('layouts.app')

@section('title', 'Crear consolidación')

@section('content')
<div class="cons-choose-page">
    <x-module-banner
        section="Operaciones"
        current="Nueva consolidación"
        title="Crear consolidación"
        subtitle="Aéreo se arma como saco. Marítimo se arma como contenedor. Elija cómo cargar los paquetes."
        back-href="{{ route('consolidations.index') }}"
        back-label="Volver a consolidaciones"
    >
        <x-slot:icon>
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/></svg>
        </x-slot:icon>
    </x-module-banner>

    <div class="cons-empty-card">
        <div>
            <h2 class="cons-choose-card-title">Abrir vacío</h2>
            <p class="cons-choose-card-text">Queda abierto para recibir. Solo puede haber un saco aéreo y un contenedor marítimo abiertos a la vez.</p>
        </div>
        <div class="cons-empty-actions">
            @foreach([['AIR', 'Abrir saco aéreo', $openAir], ['SEA', 'Abrir contenedor marítimo', $openSea]] as [$service, $label, $open])
                @if($open)
                    <a href="{{ route('consolidations.show', $open->id) }}" class="cons-empty-open">Abierto: {{ $open->code }}</a>
                @else
                    <form action="{{ route('consolidations.store-empty') }}" method="POST">
                        @csrf
                        <input type="hidden" name="service_type" value="{{ $service }}">
                        <button type="submit" class="cons-empty-btn">{{ $label }}</button>
                    </form>
                @endif
            @endforeach
        </div>
    </div>

    <div class="cons-choose-grid">
        <a href="{{ route('consolidations.create-scan') }}" class="cons-choose-card cons-choose-card-scan">
            <span class="cons-choose-icon" aria-hidden="true">▦</span>
            <h2 class="cons-choose-card-title">Crear escaneando tracking</h2>
            <p class="cons-choose-card-text">Solo campo de código: escanea o pega cada tracking o warehouse. Si el paquete está en preregistro se marca con ✓; si no, verás una advertencia y aun así se guarda.</p>
            <span class="cons-choose-cta">Continuar →</span>
        </a>

        <a href="{{ route('consolidations.create-select') }}" class="cons-choose-card cons-choose-card-select">
            <span class="cons-choose-icon" aria-hidden="true">☰</span>
            <h2 class="cons-choose-card-title">Crear seleccionando</h2>
            <p class="cons-choose-card-text">Elige los preregistros disponibles en Miami desde la tabla, con filtros por fecha y tipo de servicio (como antes).</p>
            <span class="cons-choose-cta">Continuar →</span>
        </a>
    </div>
</div>

<style>
.cons-choose-page { padding: 1.5rem 0; max-width: 56rem; margin: 0 auto; width: 100%; }
.cons-choose-hero {
    background: linear-gradient(135deg, #0A2D6F 0%, #143A8C 50%, #1E4FA8 100%);
    border-radius: 1rem;
    padding: 1.75rem 1.5rem;
    margin-bottom: 1.75rem;
    box-shadow: 0 4px 14px rgba(5, 150, 105, 0.25);
}
.cons-choose-hero-inner { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 1rem; }
.cons-choose-title { margin: 0; font-size: 1.75rem; font-weight: 700; color: #fff; letter-spacing: -0.02em; }
.cons-choose-sub { margin: 0.5rem 0 0; font-size: 0.9375rem; color: rgba(255,255,255,0.92); max-width: 40rem; line-height: 1.45; }
.cons-choose-back {
    display: inline-flex; align-items: center; padding: 0.5rem 1rem; font-size: 0.875rem; font-weight: 600;
    color: #0A2D6F; background: #fff; border: 1px solid rgba(255,255,255,0.5); border-radius: 0.5rem; text-decoration: none;
}
.cons-choose-back:hover { background: #F4F8FD; color: #0A2D6F; }
.cons-choose-grid {
    display: grid;
    grid-template-columns: 1fr;
    gap: 1.25rem;
}
@media (min-width: 768px) {
    .cons-choose-grid { grid-template-columns: 1fr 1fr; }
}
.cons-choose-card {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    padding: 1.5rem 1.35rem;
    border-radius: 0.85rem;
    border: 2px solid #e5e7eb;
    background: #fff;
    text-decoration: none;
    color: inherit;
    box-shadow: 0 1px 3px rgba(0,0,0,0.06);
    transition: border-color 0.15s, box-shadow 0.15s, transform 0.12s;
    min-height: 14rem;
}
.cons-choose-card:hover {
    border-color: #0A2D6F;
    box-shadow: 0 8px 24px rgba(30, 79, 168, 0.12);
    transform: translateY(-2px);
}
.cons-choose-card-scan { border-top: 4px solid #0A2D6F; }
.cons-choose-card-select { border-top: 4px solid #6366f1; }
.cons-choose-icon { font-size: 1.75rem; line-height: 1; margin-bottom: 0.75rem; opacity: 0.85; }
.cons-choose-card-title { margin: 0 0 0.5rem; font-size: 1.125rem; font-weight: 700; color: #111827; }
.cons-choose-card-text { margin: 0; font-size: 0.875rem; color: #4b5563; line-height: 1.5; flex: 1; }
.cons-choose-cta { margin-top: 1.25rem; font-size: 0.875rem; font-weight: 700; color: #0A2D6F; }
.cons-choose-card-select .cons-choose-cta { color: #4f46e5; }
.cons-empty-card {
    display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 1rem;
    margin-bottom: 1.25rem; padding: 1.25rem 1.35rem; border: 2px solid #e5e7eb; border-top: 4px solid #15803D;
    border-radius: 0.85rem; background: #fff; box-shadow: 0 1px 3px rgba(0,0,0,0.06);
}
.cons-empty-card > div:first-child { flex: 1 1 18rem; }
.cons-empty-actions { display: flex; flex-wrap: wrap; gap: 0.6rem; }
.cons-empty-btn, .cons-empty-open {
    display: inline-flex; align-items: center; padding: 0.65rem 1rem; border-radius: 0.6rem;
    font-size: 0.9rem; font-weight: 800; text-decoration: none; cursor: pointer;
}
.cons-empty-btn { border: 0; background: #0A2D6F; color: #fff; }
.cons-empty-open { border: 1px solid #86EFAC; background: #F0FDF4; color: #15803D; }
</style>
@endsection
