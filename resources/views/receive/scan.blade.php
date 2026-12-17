@extends('layouts.app')

@section('title', 'Recibir paquetes')

@push('styles')
@include('receive.partials.styles')
<style>
.rcv-step { margin-top: 1rem; }
.rcv-step:first-child { margin-top: 0; }
.rcv-step-title { display: flex; align-items: center; gap: 0.55rem; margin: 0 0 0.5rem; font-size: 1rem; font-weight: 800; color: var(--rcv-ink); }
.rcv-step-num {
    flex: 0 0 1.7rem; height: 1.7rem; display: inline-flex; align-items: center; justify-content: center;
    border-radius: 999px; background: var(--rcv-navy); color: #fff; font-size: 0.85rem; font-weight: 900;
}
.rcv-step.is-done .rcv-step-num { background: var(--rcv-green); }
.rcv-step-help { margin: -0.15rem 0 0.6rem; color: var(--rcv-muted); font-size: 0.88rem; font-weight: 600; line-height: 1.4; }
.rcv-step-help.is-ok { color: var(--rcv-green); font-weight: 800; }
.rcv-step-help.is-warn { color: var(--rcv-red); font-weight: 700; }

.rcv-toggle { display: grid; grid-template-columns: 1fr 1fr; gap: 0.35rem; padding: 0.3rem; border-radius: 0.9rem; background: #E2E8F0; }
.rcv-toggle button {
    padding: 0.7rem 0.5rem; border: 0; border-radius: 0.7rem; background: transparent;
    font-size: 1rem; font-weight: 800; color: #475569; cursor: pointer;
}
.rcv-toggle button.is-active { background: #fff; color: var(--rcv-navy); box-shadow: 0 1px 3px rgba(15,23,42,0.15); }

.rcv-block {
    margin-top: 0.6rem; padding: 0.6rem 0.8rem; border-radius: 0.75rem;
    background: #FEF2F2; color: var(--rcv-red); font-size: 0.9rem; font-weight: 700;
}
.rcv-block[hidden] { display: none !important; }
.rcv-block strong { display: block; margin-bottom: 0.25rem; color: var(--rcv-red); font-size: 0.98rem; }
.rcv-block p { margin: 0; }
.rcv-block a { color: inherit; font-weight: 800; }
.rcv-block:has(.rcv-block-btn) { display: flex; align-items: center; justify-content: space-between; gap: 0.6rem; }
.rcv-block-btn {
    flex: 0 0 auto; padding: 0.45rem 0.75rem; border: 0; border-radius: 0.6rem;
    background: var(--rcv-green); color: #fff; font-weight: 800; font-size: 0.85rem; cursor: pointer;
}
.rcv-block-btn:disabled { opacity: 0.6; cursor: wait; }
.rcv-target[hidden] { display: none; }

.rcv-cam { position: relative; aspect-ratio: 4 / 3; border-radius: 1rem; overflow: hidden; background: #0F172A; }
.rcv-cam-start {
    position: absolute; inset: 0; z-index: 2; display: flex; flex-direction: column; align-items: center; justify-content: center;
    gap: 0.5rem; border: 0; background: transparent; color: #E2E8F0; font-weight: 800; font-size: 1.05rem; cursor: pointer;
}
.rcv-cam-start[hidden] { display: none; }
.rcv-cam-start small { max-width: 18rem; font-weight: 600; color: #94A3B8; text-align: center; }
.rcv-snap {
    position: absolute; left: 50%; bottom: 0.9rem; transform: translateX(-50%); z-index: 5;
    display: flex; align-items: center; justify-content: center; gap: 0.5rem; white-space: nowrap;
    padding: 0.75rem 1.4rem; border: 3px solid #fff; border-radius: 999px;
    background: rgba(15, 23, 42, 0.55); color: #fff; font-size: 1.05rem; font-weight: 800; cursor: pointer;
    box-shadow: 0 4px 14px rgba(0, 0, 0, 0.35);
}
.rcv-snap[hidden] { display: none; }
.rcv-snap.is-ready { background: #fff; color: var(--rcv-navy); }
.rcv-snap:disabled { opacity: 0.6; cursor: wait; }
.rcv-code {
    position: absolute; left: 0.6rem; right: 0.6rem; top: 0.6rem; z-index: 5;
    display: flex; flex-direction: column; align-items: center; gap: 0.15rem; text-align: center;
    padding: 0.55rem 0.75rem; border-radius: 0.85rem; background: rgba(255, 255, 255, 0.95); color: var(--rcv-navy);
    box-shadow: 0 4px 14px rgba(0, 0, 0, 0.3);
}
.rcv-code[hidden] { display: none; }
.rcv-code-label { font-size: 0.72rem; font-weight: 800; letter-spacing: 0.04em; text-transform: uppercase; color: #15803D; }
.rcv-code-text { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 1.15rem; font-weight: 800; word-break: break-all; }
.rcv-code-retry { border: 0; background: transparent; color: #B91C1C; font-size: 0.82rem; font-weight: 700; text-decoration: underline; cursor: pointer; padding: 0.15rem; }
.rcv-code.is-dup { background: #FEF2F2; color: #991B1B; border: 2px solid #DC2626; }
.rcv-code.is-dup .rcv-code-label { color: #DC2626; }
.rcv-code-dup { font-size: 0.8rem; font-weight: 700; }
.rcv-code-dup[hidden], .rcv-code-retry[hidden] { display: none; }
.rcv-clear {
    margin-top: 0.35rem; padding: 0.6rem 2.2rem; border: 0; border-radius: 999px; cursor: pointer;
    background: #DC2626; color: #fff; font-size: 1.05rem; font-weight: 800; box-shadow: 0 3px 10px rgba(220, 38, 38, 0.35);
}
.rcv-clear[hidden] { display: none; }
.rcv-dup {
    display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; margin-top: 0.5rem;
    padding: 0.6rem 0.75rem; border-radius: 0.75rem; background: #FEF2F2; border: 2px solid #DC2626; color: #991B1B; font-weight: 700; font-size: 0.9rem;
}
.rcv-dup[hidden] { display: none; }
.rcv-dup .rcv-clear { margin-top: 0; padding: 0.55rem 1.3rem; flex-shrink: 0; }
.rcv-flash { position: absolute; inset: 0; z-index: 6; background: #fff; opacity: 0; pointer-events: none; }
.rcv-flash.is-on { animation: rcvFlash 0.35s ease-out; }
@keyframes rcvFlash { from { opacity: 0.85; } to { opacity: 0; } }
.rcv-fallback[hidden] { display: none; }

.rcv-field { margin-top: 0.85rem; }
.rcv-label { display: block; margin-bottom: 0.3rem; font-size: 0.8rem; font-weight: 800; color: #475569; }
.rcv-label-opt { font-weight: 600; color: #94A3B8; }
.rcv-input {
    width: 100%; padding: 0.8rem 0.9rem; border: 1px solid #CBD5E1; border-radius: 0.75rem;
    font-size: 1rem; font-weight: 700; background: #fff;
}
.rcv-input--tracking { font-family: ui-monospace, monospace; text-transform: uppercase; }
.rcv-dims { display: flex; align-items: center; gap: 0.4rem; }
.rcv-dims .rcv-dim { flex: 1 1 0; min-width: 0; padding: 0.8rem 0.4rem; text-align: center; font-size: 1.15rem; }
.rcv-dim-x { flex: none; font-size: 1.3rem; font-weight: 800; color: #64748B; }
.rcv-dim-preview { margin: 0.35rem 0 0; font-size: 0.82rem; font-weight: 700; color: #0A2D6F; }
.rcv-dim-preview.is-incomplete { color: #B45309; }

.rcv-photo-row {
    display: flex; align-items: center; gap: 0.7rem; margin-top: 0.75rem; padding: 0.6rem 0.75rem;
    border: 1px dashed #CBD5E1; border-radius: 0.85rem; background: #F8FAFC;
}
.rcv-photo-thumb[hidden] { display: none; }
.rcv-photo-row.is-ok { border-style: solid; border-color: #86EFAC; background: #F0FDF4; }
.rcv-photo-thumb {
    flex: 0 0 3.4rem; height: 3.4rem; border-radius: 0.55rem; object-fit: cover; background: #E2E8F0;
    display: inline-flex; align-items: center; justify-content: center; color: #94A3B8;
}
.rcv-photo-text { flex: 1; min-width: 0; margin: 0; font-size: 0.88rem; font-weight: 700; color: var(--rcv-muted); }
.rcv-photo-row.is-ok .rcv-photo-text { color: var(--rcv-green); }
.rcv-fallback {
    flex: 0 0 auto; padding: 0.45rem 0.7rem; border: 1px solid #CBD5E1; border-radius: 0.6rem; background: #fff;
    color: var(--rcv-navy); font-weight: 800; font-size: 0.82rem; cursor: pointer;
}

.rcv-chips { display: flex; flex-wrap: wrap; gap: 0.45rem; }
.rcv-chip {
    flex: 1 1 0; min-width: 6rem; padding: 0.7rem 0.5rem; border: 1.5px solid #CBD5E1; border-radius: 0.75rem;
    background: #fff; font-weight: 800; font-size: 0.9rem; color: #334155; cursor: pointer;
}
.rcv-chip.is-active { border-color: var(--rcv-navy); background: var(--rcv-navy); color: #fff; }
.rcv-chip[hidden] { display: none; }
.rcv-step[hidden] { display: none; }
.rcv-type-help { margin: 0.5rem 0 0; font-size: 0.85rem; font-weight: 600; color: var(--rcv-muted); line-height: 1.4; }
.rcv-weight { position: relative; }
.rcv-weight .rcv-input { padding-right: 3rem; font-size: 1.9rem; text-align: center; }
.rcv-weight-unit { position: absolute; right: 1rem; top: 50%; transform: translateY(-50%); font-weight: 800; color: var(--rcv-muted); }

.rcv-summary { margin-top: 1.1rem; }
.rcv-target { margin: 0; padding: 0.7rem 0.85rem; border-radius: 0.75rem; font-weight: 800; font-size: 0.92rem; background: #F1F5F9; }
.rcv-target small { display: block; margin-bottom: 0.1rem; font-size: 0.72rem; font-weight: 800; letter-spacing: 0.04em; text-transform: uppercase; opacity: 0.8; }
.rcv-target.is-AIR_SACK { background: #EAF1FC; color: var(--rcv-blue); }
.rcv-target.is-E_CONTAINER { background: #E8F6EE; color: var(--rcv-green); }
.rcv-target.is-LOOSE { background: #FFF1E6; color: var(--rcv-orange); }
.rcv-target.is-missing { background: #FEF2F2; color: var(--rcv-red); }
.rcv-missing { margin: 0.55rem 0 0; font-size: 0.88rem; font-weight: 700; color: #92400E; }
.rcv-missing[hidden] { display: none; }
.rcv-error { margin: 0.85rem 0 0; padding: 0.7rem 0.85rem; border-radius: 0.75rem; background: #FEF2F2; color: var(--rcv-red); font-weight: 700; font-size: 0.9rem; }
.rcv-save { margin-top: 0.8rem; }

.rcv-toast {
    position: fixed; left: 50%; top: calc(1rem + env(safe-area-inset-top)); transform: translateX(-50%); z-index: 95;
    display: flex; align-items: center; gap: 0.75rem; width: min(26rem, calc(100vw - 2rem));
    padding: 0.85rem 1rem; border-radius: 1rem; background: var(--rcv-blue); color: #fff;
    box-shadow: 0 12px 30px rgba(15, 23, 42, 0.35); animation: rcvToastIn 0.18s ease-out;
}
.rcv-toast[hidden] { display: none; }
.rcv-toast.is-E_CONTAINER { background: var(--rcv-green); }
.rcv-toast.is-LOOSE { background: var(--rcv-orange); }
.rcv-toast-check {
    flex: 0 0 2.4rem; height: 2.4rem; display: inline-flex; align-items: center; justify-content: center;
    border-radius: 999px; background: rgba(255, 255, 255, 0.25); font-size: 1.4rem; font-weight: 900;
}
.rcv-toast-body { min-width: 0; }
.rcv-toast-body strong { display: block; font-size: 1.05rem; font-weight: 900; }
.rcv-toast-body small { display: block; font-size: 0.85rem; font-weight: 700; opacity: 0.92; word-break: break-all; }
.rcv-toast-body small[hidden] { display: none; }
@keyframes rcvToastIn { from { opacity: 0; transform: translate(-50%, -0.6rem); } to { opacity: 1; transform: translate(-50%, 0); } }
.rcv-recent-wrap { margin-top: 1.25rem; }

.rcv-layout { display: grid; grid-template-columns: minmax(0, 1fr); grid-template-areas: "head" "cam" "form"; }
.rcv-area-head { grid-area: head; }
.rcv-area-cam { grid-area: cam; }
.rcv-area-form { grid-area: form; margin-top: 1.1rem; }
@media (min-width: 768px) {
    .rcv-layout {
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); grid-template-areas: "head head" "cam form";
        column-gap: 1.75rem; row-gap: 1.25rem; align-items: start;
        padding: 1.25rem; border: 1px solid var(--rcv-line); border-radius: 1rem; background: #fff;
    }
    .rcv-area-head { padding-bottom: 1.1rem; border-bottom: 1px solid var(--rcv-line); }
    .rcv-area-head .rcv-toggle { max-width: 26rem; }
    .rcv-step, .rcv-area-form { margin-top: 0; }
    .rcv-area-form .rcv-step + .rcv-step { margin-top: 1.1rem; }
}
</style>
@endpush

@section('content')
<div class="rcv-page rcv-page--scan" id="rcvApp">
    <div class="rcv-desktop-only">
        <x-module-banner section="General" current="Recibir paquetes" title="Recibir paquetes" subtitle="Escanee, tome la foto y guarde.">
            <x-slot:icon>
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 7.5V5.25A1.5 1.5 0 0 1 5.25 3.75H7.5m9 0h2.25a1.5 1.5 0 0 1 1.5 1.5V7.5m0 9v2.25a1.5 1.5 0 0 1-1.5 1.5H16.5m-9 0H5.25a1.5 1.5 0 0 1-1.5-1.5V16.5M7.5 12h9"/></svg>
            </x-slot:icon>
            <x-slot:actions>
                <a href="{{ route('receive.index') }}" class="mb-btn mb-btn-secondary">Resumen de hoy</a>
            </x-slot:actions>
        </x-module-banner>
    </div>

    <div class="rcv-layout">
        <section class="rcv-step rcv-area-head" id="rcvStep1">
            <p class="rcv-step-title"><span class="rcv-step-num">1</span> Servicio</p>
            <div class="rcv-toggle" role="tablist" aria-label="Servicio">
                <button type="button" data-service="AIR">Aéreo</button>
                <button type="button" data-service="SEA">Marítimo</button>
            </div>
            <div class="rcv-block" id="rcvBlock" role="alert" hidden></div>
        </section>

        <section class="rcv-step rcv-area-cam" id="rcvStep2">
            <p class="rcv-step-title"><span class="rcv-step-num">2</span> Tracking y foto</p>
            <p class="rcv-step-help" id="rcvCamHelp"></p>
            <div class="rcv-cam" id="rcvCam">
                <button type="button" class="rcv-cam-start" id="rcvCamStart">
                    <svg width="34" height="34" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6.83 6.18A2.31 2.31 0 0 1 8.82 5h6.36c.83 0 1.6.45 2 1.18l.69 1.2c.2.36.58.58.99.58H19.5A2.25 2.25 0 0 1 21.75 10.2v7.55A2.25 2.25 0 0 1 19.5 20h-15a2.25 2.25 0 0 1-2.25-2.25V10.2A2.25 2.25 0 0 1 4.5 7.96h.64c.41 0 .79-.22.99-.58l.7-1.2ZM16.5 13.5a4.5 4.5 0 1 1-9 0 4.5 4.5 0 0 1 9 0Z"/></svg>
                    Activar cámara
                </button>
                <button type="button" class="rcv-snap" id="rcvSnap" hidden>
                <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6.83 6.18A2.31 2.31 0 0 1 8.82 5h6.36c.83 0 1.6.45 2 1.18l.69 1.2c.2.36.58.58.99.58H19.5A2.25 2.25 0 0 1 21.75 10.2v7.55A2.25 2.25 0 0 1 19.5 20h-15a2.25 2.25 0 0 1-2.25-2.25V10.2A2.25 2.25 0 0 1 4.5 7.96h.64c.41 0 .79-.22.99-.58l.7-1.2ZM16.5 13.5a4.5 4.5 0 1 1-9 0 4.5 4.5 0 0 1 9 0Z"/></svg>
                <span id="rcvSnapText">Tomar foto</span>
            </button>
                <div class="rcv-code" id="rcvCode" hidden>
                    <span class="rcv-code-label" id="rcvCodeLabel">Tracking leído</span>
                    <strong class="rcv-code-text" id="rcvCodeText"></strong>
                    <span class="rcv-code-dup" id="rcvCodeDup" hidden></span>
                    <button type="button" class="rcv-code-retry" id="rcvRescan">No es este · escanear otra vez</button>
                    <button type="button" class="rcv-clear" id="rcvClearCam" hidden>Limpiar</button>
                </div>
                <span class="rcv-flash" id="rcvFlash" aria-hidden="true"></span>
            </div>

            <div class="rcv-field">
                <label class="rcv-label" for="rcvTracking">Tracking <span id="rcvTrackingHint"></span></label>
                <input type="text" id="rcvTracking" class="rcv-input rcv-input--tracking" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="Escanee o escriba">
            </div>
            <div class="rcv-dup" id="rcvDup" role="alert" hidden>
                <span class="rcv-dup-text" id="rcvDupText"></span>
                <button type="button" class="rcv-clear" id="rcvClear">Limpiar</button>
            </div>

            <div class="rcv-photo-row" id="rcvPhotoRow">
                <span class="rcv-photo-thumb" id="rcvThumbEmpty" aria-hidden="true">
                    <svg width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.16-5.16a2.25 2.25 0 0 1 3.18 0l5.16 5.16m-1.5-1.5 1.41-1.41a2.25 2.25 0 0 1 3.18 0l2.91 2.91M3.75 20.25h16.5a1.5 1.5 0 0 0 1.5-1.5V5.25a1.5 1.5 0 0 0-1.5-1.5H3.75a1.5 1.5 0 0 0-1.5 1.5v13.5a1.5 1.5 0 0 0 1.5 1.5Z"/></svg>
                </span>
                <img class="rcv-photo-thumb" id="rcvThumb" alt="Foto del paquete" hidden>
                <p class="rcv-photo-text" id="rcvPhotoStatus">Sin foto</p>
                <button type="button" class="rcv-fallback" id="rcvFallbackBtn"><span class="rcv-mobile-only">Usar cámara del teléfono</span><span class="rcv-desktop-only">Subir foto</span></button>
            </div>
            <input type="file" id="rcvFallbackInput" accept="image/*" capture="environment" hidden>
        </section>

        <div class="rcv-area-form">
            <section class="rcv-step" id="rcvStep3">
                <p class="rcv-step-title"><span class="rcv-step-num">3</span> Tipo</p>
                <div class="rcv-chips" id="rcvTypes">
                    <button type="button" class="rcv-chip" data-type="PAQUETERIA">Paquetería</button>
                    <button type="button" class="rcv-chip" data-type="DROPOFF">Dropoff</button>
                </div>

                <div class="rcv-field" id="rcvDimWrap" hidden>
                    <label class="rcv-label" for="rcvDimL">Medidas (pulg.) <span class="rcv-label-opt">· opcional</span></label>
                    <div class="rcv-dims" id="rcvDimension">
                        <input type="text" id="rcvDimL" class="rcv-input rcv-dim" inputmode="decimal" enterkeyhint="next" autocomplete="off" placeholder="Largo" aria-label="Largo en pulgadas">
                        <span class="rcv-dim-x" aria-hidden="true">×</span>
                        <input type="text" id="rcvDimW" class="rcv-input rcv-dim" inputmode="decimal" enterkeyhint="next" autocomplete="off" placeholder="Ancho" aria-label="Ancho en pulgadas">
                        <span class="rcv-dim-x" aria-hidden="true">×</span>
                        <input type="text" id="rcvDimH" class="rcv-input rcv-dim" inputmode="decimal" enterkeyhint="done" autocomplete="off" placeholder="Alto" aria-label="Alto en pulgadas">
                    </div>
                    <p class="rcv-dim-preview" id="rcvDimPreview" hidden></p>
                </div>
            </section>

            <section class="rcv-step" id="rcvStep4">
                <p class="rcv-step-title"><span class="rcv-step-num" id="rcvWeightNum">4</span> <span id="rcvWeightLabel">Peso (lb)</span></p>
                <div class="rcv-weight">
                    <input type="text" id="rcvWeight" class="rcv-input" inputmode="decimal" autocomplete="off" placeholder="0.00" aria-labelledby="rcvWeightLabel">
                    <span class="rcv-weight-unit">lb</span>
                </div>
            </section>

            <div class="rcv-summary">
                <p class="rcv-target" id="rcvTarget"></p>
                <p class="rcv-missing" id="rcvMissing" hidden></p>
                <p class="rcv-error" id="rcvError" role="alert" hidden></p>
                <button type="button" class="rcv-primary rcv-save" id="rcvSave">Guardar y siguiente</button>
            </div>
        </div>
    </div>

    <section class="rcv-recent-wrap">
        <p class="rcv-section-title">Últimos 5</p>
        <ul class="rcv-recent" id="rcvRecent"></ul>
    </section>

    <div class="rcv-toast" id="rcvToast" role="status" aria-live="polite" hidden>
        <span class="rcv-toast-check" aria-hidden="true">✓</span>
        <span class="rcv-toast-body">
            <strong id="rcvToastTarget"></strong>
            <small id="rcvToastLine"></small>
            <small id="rcvToastNote" hidden></small>
        </span>
    </div>
</div>

@include('preregistrations.partials.camera-scan-photo')
@include('receive.partials.nav')
@endsection

@push('scripts')
@include('partials.compress-image-script')
<script>
(function () {
    var STORE_URL = @json(route('receive.store'));
    var CHECK_URL = @json(route('receive.check'));
    var CONSOLIDATIONS_URL = @json(route('consolidations.create'));
    var E_CONTAINER_URL = @json(route('receive.e-container'));
    var state = {
        service: @json($initialService) || localStorage.getItem('receive.service') || 'AIR',
        type: localStorage.getItem('receive.type') === 'DROPOFF' ? 'DROPOFF' : 'PAQUETERIA',
        destinations: @json($destinations),
        photo: null,
        thumbUrl: null,
        saving: false,
        cameraOn: false,
        camera: 'off',
        cameraMessage: '',
        duplicate: null,
        checkedCode: ''
    };
    if (state.service !== 'AIR' && state.service !== 'SEA') state.service = 'AIR';

    var el = function (id) { return document.getElementById(id); };
    var camBox = el('rcvCam'), camStart = el('rcvCamStart'), camHelp = el('rcvCamHelp');
    var thumb = el('rcvThumb'), thumbEmpty = el('rcvThumbEmpty'), photoRow = el('rcvPhotoRow');
    var snapBtn = el('rcvSnap'), snapText = el('rcvSnapText');
    var tracking = el('rcvTracking'), trackingHint = el('rcvTrackingHint'), photoStatus = el('rcvPhotoStatus');
    var dimWrap = el('rcvDimWrap');
    var dims = [el('rcvDimL'), el('rcvDimW'), el('rcvDimH')];
    var dimPreview = el('rcvDimPreview');
    function dimNumber(input) {
        var v = String(input.value || '').replace(',', '.').trim();
        return v !== '' && parseFloat(v) > 0 ? v : '';
    }
    function dimFilledCount() {
        return dims.filter(function (d) { return String(d.value || '').trim() !== ''; }).length;
    }
    // Medidas como «20x15x10»; vacío si no se escribió nada.
    function dimensionValue() {
        var parts = dims.map(dimNumber);
        return parts.every(Boolean) ? parts.join('x') : '';
    }
    function renderDimPreview() {
        var count = dimFilledCount();
        dimPreview.hidden = count === 0;
        var complete = dimensionValue() !== '';
        dimPreview.classList.toggle('is-incomplete', !complete);
        dimPreview.textContent = complete
            ? 'Medidas: ' + dims.map(dimNumber).join(' × ') + ' pulg.'
            : 'Falta ' + dims.map(function (d, i) { return dimNumber(d) ? null : ['largo', 'ancho', 'alto'][i]; }).filter(Boolean).join(' y ');
    }
    dims.forEach(function (input, i) {
        input.addEventListener('input', function () {
            // Si escriben x, *, espacio o guion, pasar a la siguiente casilla.
            var v = String(input.value || '');
            if (/[x×*\s-]$/i.test(v)) {
                input.value = v.replace(/[x×*\s-]+$/i, '');
                if (dims[i + 1]) dims[i + 1].focus();
            }
            input.value = input.value.replace(/[^0-9.,]/g, '');
            renderDimPreview();
        });
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && dims[i + 1]) { e.preventDefault(); dims[i + 1].focus(); }
        });
    });
    var weight = el('rcvWeight'), weightLabel = el('rcvWeightLabel');
    var errorBox = el('rcvError'), saveBtn = el('rcvSave'), target = el('rcvTarget');
    var block = el('rcvBlock'), missingBox = el('rcvMissing');
    var fallbackBtn = el('rcvFallbackBtn'), fallbackInput = el('rcvFallbackInput');
    var toast = el('rcvToast');
    var toastTimer = null;
    var audioCtx = null;

    function escapeHtml(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (ch) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
        });
    }

    function unlockAudio() {
        try {
            if (!audioCtx) {
                var Ctx = window.AudioContext || window.webkitAudioContext;
                if (Ctx) audioCtx = new Ctx();
            }
            if (audioCtx && audioCtx.state === 'suspended') audioCtx.resume();
        } catch (e) {}
    }

    function beep(ok) {
        try { if (navigator.vibrate) navigator.vibrate(ok ? 120 : [80, 60, 80]); } catch (e) {}
        if (!audioCtx) return;
        try {
            var notes = ok ? [880, 1320] : [300, 220];
            notes.forEach(function (freq, i) {
                var osc = audioCtx.createOscillator();
                var gain = audioCtx.createGain();
                var start = audioCtx.currentTime + i * 0.13;
                osc.type = ok ? 'sine' : 'square';
                osc.frequency.value = freq;
                gain.gain.setValueAtTime(0.0001, start);
                gain.gain.exponentialRampToValueAtTime(0.35, start + 0.01);
                gain.gain.exponentialRampToValueAtTime(0.0001, start + 0.12);
                osc.connect(gain);
                gain.connect(audioCtx.destination);
                osc.start(start);
                osc.stop(start + 0.13);
            });
        } catch (e) {}
    }

    function resolveTarget() {
        var d = state.destinations || {};
        if (state.service === 'AIR') {
            var air = d.AIR || {};
            if (!air.open) return { missing: true, text: 'No hay saco aéreo abierto.' };
            return { type: 'AIR_SACK', text: air.label + ' · ' + air.count + ' paq.' };
        }
        var sea = d.SEA || {};
        if (!sea.open) return { missing: true, text: 'No hay contenedor marítimo abierto.' };
        if (state.type === 'PAQUETERIA') {
            if (!sea.child_open) return { missing: true, openEContainer: true, text: sea.label + ' no tiene E-container abierto.' };
            return { type: 'E_CONTAINER', text: sea.child_label + ' · ' + sea.label + ' · ' + sea.count + ' paq.' };
        }
        return { type: 'LOOSE', text: 'Suelto en ' + sea.label };
    }

    function openEContainer() {
        if (state.openingEContainer) return;
        state.openingEContainer = true;
        showError('');
        render();
        fetch(E_CONTAINER_URL, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
            },
            credentials: 'same-origin'
        }).then(function (res) {
            return res.json().catch(function () { return {}; }).then(function (data) { return { ok: res.ok, data: data }; });
        }).then(function (r) {
            if (r.data && r.data.destinations) state.destinations = r.data.destinations;
            if (!r.ok) showError((r.data && r.data.message) || 'No se pudo abrir el E-container.');
        }).catch(function () {
            showError('Sin conexión. Intente de nuevo.');
        }).finally(function () {
            state.openingEContainer = false;
            render();
        });
    }

    function missingFields() {
        var list = [];
        if (state.type !== 'DROPOFF' && !String(tracking.value || '').trim()) list.push('tracking');
        if (!state.photo) list.push('foto');
        if (state.service === 'SEA' && !String(weight.value || '').trim()) list.push('peso');
        return list;
    }

    function joinList(list) {
        return list.join(', ');
    }

    function renderCameraHelp() {
        var hasTracking = !!String(tracking.value || '').trim() || state.type === 'DROPOFF';
        var cls = 'rcv-step-help';
        var text;
        if (state.duplicate) {
            cls += ' is-warn'; text = 'Ese tracking ya está registrado. Toque «Limpiar» para el siguiente.';
        } else if (state.photo && hasTracking) {
            cls += ' is-ok'; text = '✓ Listo';
        } else if (state.camera === 'failed') {
            cls += ' is-warn'; text = state.cameraMessage || 'Cámara no disponible. Escriba el tracking.';
        } else if (state.camera === 'off') {
            text = 'Active la cámara y apunte al código.';
        } else if (state.camera === 'starting') {
            text = 'Abriendo cámara…';
        } else if (!hasTracking) {
            text = (state.scanSince && Date.now() - state.scanSince > 5000)
                ? '¿No lee? Aleje el teléfono (20–30 cm) y use + para acercar.'
                : 'Apunte al código de barras o QR.';
        } else {
            cls += ' is-ok'; text = 'Revise el tracking. Si está bien, toque «Tomar foto».';
        }
        camHelp.className = cls;
        camHelp.textContent = text;
    }

    function render() {
        document.querySelectorAll('.rcv-toggle [data-service]').forEach(function (b) {
            b.classList.toggle('is-active', b.getAttribute('data-service') === state.service);
        });
        var dropoffChip = document.querySelector('[data-type="DROPOFF"]');
        if (dropoffChip) dropoffChip.hidden = state.service !== 'SEA';
        if (state.service !== 'SEA' && state.type === 'DROPOFF') state.type = 'PAQUETERIA';
        // Aéreo solo tiene Paquetería: no hace falta elegir tipo.
        el('rcvStep3').hidden = state.service !== 'SEA';
        el('rcvWeightNum').textContent = state.service === 'SEA' ? '4' : '3';
        document.querySelectorAll('#rcvTypes [data-type]').forEach(function (b) {
            b.classList.toggle('is-active', b.getAttribute('data-type') === state.type);
        });
        dimWrap.hidden = state.type !== 'DROPOFF';
        weight.placeholder = state.service === 'SEA' ? 'Obligatorio' : 'Opcional';
        trackingHint.textContent = state.type === 'DROPOFF' ? '(opcional)' : '';

        var t = resolveTarget();
        block.hidden = !t.missing;
        if (t.missing) {
            block.innerHTML = t.openEContainer
                ? '<span>' + escapeHtml(t.text) + '</span><button type="button" class="rcv-block-btn" id="rcvOpenEContainer"' + (state.openingEContainer ? ' disabled' : '') + '>'
                    + (state.openingEContainer ? 'Abriendo…' : 'Abrir E-container') + '</button>'
                : escapeHtml(t.text) + ' <a href="' + CONSOLIDATIONS_URL + '">Abrir</a>';
            var openBtn = el('rcvOpenEContainer');
            if (openBtn) openBtn.addEventListener('click', openEContainer);
        }
        target.hidden = !!t.missing;
        target.className = 'rcv-target is-' + (t.type || '');
        target.textContent = t.missing ? '' : 'Va a: ' + t.text;

        var missing = t.missing ? [] : missingFields();
        missingBox.hidden = !missing.length;
        missingBox.textContent = missing.length ? 'Falta: ' + joinList(missing) : '';

        el('rcvStep1').classList.toggle('is-done', !t.missing);
        el('rcvStep2').classList.toggle('is-done', !!state.photo && (state.type === 'DROPOFF' || !!String(tracking.value || '').trim()));
        el('rcvStep3').classList.toggle('is-done', true);
        el('rcvStep4').classList.toggle('is-done', !!String(weight.value || '').trim());

        saveBtn.disabled = !!t.missing || state.saving || !!state.duplicate;
        renderCameraHelp();
        refreshSnap();

        localStorage.setItem('receive.service', state.service);
        localStorage.setItem('receive.type', state.type);
    }

    function setPhoto(file) {
        state.photo = file;
        if (state.thumbUrl) URL.revokeObjectURL(state.thumbUrl);
        state.thumbUrl = file ? URL.createObjectURL(file) : null;
        thumb.hidden = !file;
        thumbEmpty.hidden = !!file;
        if (file) thumb.src = state.thumbUrl;
        photoRow.classList.toggle('is-ok', !!file);
        photoStatus.textContent = file ? '✓ Foto lista' : 'Sin foto';
        render();
    }

    function refreshSnap() {
        var hasCode = !!String(tracking.value || '').trim() || state.type === 'DROPOFF';
        // «Tomar foto» aparece en la misma cámara cuando ya se leyó el tracking (o si ya hay foto, para repetirla).
        snapBtn.hidden = !state.cameraOn || state.camera === 'failed' || (!hasCode && !state.photo) || !!state.duplicate;
        // Un solo botón de cámara: la otra opción solo aparece si la cámara en vivo no sirve.
        fallbackBtn.hidden = state.camera === 'live' || state.camera === 'starting' || (IS_PHONE && state.camera !== 'failed');
        snapText.textContent = state.photo ? 'Repetir foto' : 'Tomar foto';
        var code = String(tracking.value || '').trim();
        var codeBox = el('rcvCode');
        codeBox.hidden = !state.cameraOn || state.camera !== 'live' || !code;
        el('rcvCodeText').textContent = code;
        var dup = state.duplicate;
        codeBox.classList.toggle('is-dup', !!dup);
        el('rcvCodeLabel').textContent = dup ? 'Ya registrado' : 'Tracking leído';
        el('rcvCodeDup').hidden = !dup;
        el('rcvCodeDup').textContent = dup ? duplicateDetail(dup) : '';
        el('rcvRescan').hidden = !!state.photo || !!dup;
        el('rcvClearCam').hidden = !dup;
        // Sin cámara en vivo (computadora o tracking escrito) el aviso va bajo el campo.
        el('rcvDup').hidden = !dup || !codeBox.hidden;
        el('rcvDupText').textContent = dup ? 'Ya registrado' + (dup.warehouse_code || dup.when ? ': ' + duplicateDetail(dup) : '.') : '';
        snapBtn.classList.toggle('is-ready', !state.photo && (!!tracking.value || state.type === 'DROPOFF'));
    }

    function showError(message) {
        errorBox.textContent = message || '';
        errorBox.hidden = !message;
    }

    function controller() { return window.skylinkScanPhotoController; }
    var IS_PHONE = !!(window.matchMedia && window.matchMedia('(pointer: coarse)').matches);

    function startCamera() {
        unlockAudio();
        if (state.cameraOn || typeof window.skylinkOpenScanPhotoCamera !== 'function') return;
        state.cameraOn = true;
        state.camera = 'starting';
        camStart.hidden = true;
        render();
        window.skylinkOpenScanPhotoCamera({
            inlineHost: camBox,
            trackingInput: tracking,
            onCameraState: function (name, message) {
                if (name === 'live' && state.camera !== 'live') state.scanSince = Date.now();
                state.camera = name;
                state.cameraMessage = message || '';
                render();
            },
            onCapture: function (code, file) {
                if (code) tracking.value = code;
                var flash = el('rcvFlash');
                flash.classList.remove('is-on');
                void flash.offsetWidth;
                flash.classList.add('is-on');
                beep(true);
                setPhoto(file);
            }
        });
    }

    camStart.addEventListener('click', startCamera);
    // Vuelve a buscar otro tracking: limpia tracking, foto y aviso de repetido.
    function clearTracking() {
        unlockAudio();
        var ctl = controller();
        state.duplicate = null;
        state.checkedCode = '';
        setPhoto(null);
        tracking.value = '';
        showError('');
        state.scanSince = Date.now();
        if (state.cameraOn && ctl && ctl.isOpen()) ctl.resume();
        else tracking.focus();
        render();
    }
    el('rcvRescan').addEventListener('click', clearTracking);
    el('rcvClear').addEventListener('click', clearTracking);
    el('rcvClearCam').addEventListener('click', clearTracking);

    function duplicateDetail(dup) {
        return [dup.warehouse_code, dup.when].filter(Boolean).join(' · ');
    }

    // Apenas se lee o escribe un tracking, se pregunta si ya está registrado.
    var checkTimer = null;
    function checkDuplicate() {
        var code = String(tracking.value || '').replace(/\s+/g, '').toUpperCase();
        if (!code) {
            state.duplicate = null;
            state.checkedCode = '';
            return;
        }
        if (code === state.checkedCode) return;
        state.checkedCode = code;
        state.duplicate = null;
        fetch(CHECK_URL + '?tracking=' + encodeURIComponent(code), {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        }).then(function (res) { return res.ok ? res.json() : null; }).then(function (data) {
            var now = String(tracking.value || '').replace(/\s+/g, '').toUpperCase();
            if (!data || now !== code) return;
            state.duplicate = data.exists ? data : null;
            if (data.exists) beep(false);
            render();
        }).catch(function () {});
    }
    function scheduleDuplicateCheck(now) {
        if (checkTimer) clearTimeout(checkTimer);
        checkTimer = setTimeout(checkDuplicate, now ? 0 : 400);
    }
    // Refresca el consejo de enfoque mientras se busca el código.
    setInterval(function () {
        if (state.camera === 'live' && !String(tracking.value || '').trim()) renderCameraHelp();
    }, 1000);

    document.querySelectorAll('.rcv-toggle [data-service]').forEach(function (b) {
        b.addEventListener('click', function () {
            state.service = b.getAttribute('data-service');
            showError('');
            render();
        });
    });
    document.querySelectorAll('#rcvTypes [data-type]').forEach(function (b) {
        b.addEventListener('click', function () {
            state.type = b.getAttribute('data-type');
            showError('');
            render();
        });
    });

    function useTypedTracking() {
        var value = String(tracking.value || '').replace(/\s+/g, '').toUpperCase();
        tracking.value = value;
        render();
        if (!value || state.photo) return;
        var ctl = controller();
        if (state.cameraOn && ctl && ctl.isOpen() && ctl.useTracking(value)) return;
    }
    tracking.addEventListener('change', useTypedTracking);
    tracking.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); useTypedTracking(); }
    });

    function openFilePicker() {
        unlockAudio();
        fallbackInput.click();
    }

    snapBtn.addEventListener('click', function () {
        unlockAudio();
        var ctl = controller();
        if (state.cameraOn && ctl && ctl.isOpen() && (!ctl.isLive || ctl.isLive())) {
            snapBtn.disabled = true;
            ctl.snap().then(function () { snapBtn.disabled = false; }, function () { snapBtn.disabled = false; });
            return;
        }
        showError('La cámara no está lista. Use «Subir foto».');
    });
    tracking.addEventListener('input', function (e) {
        var typed = String(tracking.value || '').replace(/\s+/g, '').toUpperCase();
        if (state.duplicate && typed !== state.checkedCode) state.duplicate = null;
        // Leído por la cámara: sonido de OK solo si no resulta repetido (se avisa con otro sonido).
        if (!state.photo && !e.isTrusted && tracking.value) beep(true);
        scheduleDuplicateCheck(!e.isTrusted);
        render();
    });
    [weight].concat(dims).forEach(function (input) { input.addEventListener('input', render); });
    fallbackBtn.addEventListener('click', openFilePicker);
    fallbackInput.addEventListener('change', function () {
        var file = fallbackInput.files && fallbackInput.files[0];
        fallbackInput.value = '';
        if (!file) return;
        var ready = window.skylinkCompressImage ? window.skylinkCompressImage(file).catch(function () { return file; }) : Promise.resolve(file);
        ready.then(function (f) { setPhoto(f); showError(''); });
    });

    function validate() {
        var missing = missingFields();
        if (missing.length) return 'Falta: ' + joinList(missing);
        var w = String(weight.value || '').replace(',', '.').trim();
        if (w && !(parseFloat(w) > 0)) return 'Peso no válido.';
        if (state.type === 'DROPOFF' && dimFilledCount() > 0 && !dimensionValue()) {
            return 'Complete largo, ancho y alto, o deje las medidas vacías.';
        }
        return '';
    }

    function renderRecent(rows) {
        var list = el('rcvRecent');
        if (!rows || !rows.length) {
            list.innerHTML = '<li class="rcv-recent-empty">Todavía no hay paquetes recibidos.</li>';
            return;
        }
        list.innerHTML = rows.map(function (r) {
            return '<li><a href="' + escapeHtml(r.url) + '">'
                + '<span class="rcv-recent-code">' + escapeHtml(r.tracking) + '</span>'
                + '<span class="rcv-tag rcv-tag--' + escapeHtml(r.target_type || '') + '">' + escapeHtml(r.target_label) + '</span>'
                + '<span class="rcv-recent-time">' + escapeHtml(r.time || '') + '</span>'
                + '</a></li>';
        }).join('');
    }

    function showSaved(data) {
        var type = (data.target && data.target.type) || 'AIR_SACK';
        var pkg = data.package || {};
        toast.className = 'rcv-toast is-' + type;
        el('rcvToastTarget').textContent = 'Agregado a ' + ((data.target && data.target.label) || 'destino');
        el('rcvToastLine').textContent = [pkg.tracking || pkg.warehouse_code, pkg.weight ? pkg.weight + ' lb' : '']
            .filter(Boolean).join(' · ');
        var notes = [];
        if (data.prealert && data.prealert.name) notes.push('Prealertado: ' + data.prealert.name + (data.prealert.agency_name ? ' · ' + data.prealert.agency_name : ''));
        if (data.warning) notes.push(data.warning);
        el('rcvToastNote').hidden = !notes.length;
        el('rcvToastNote').textContent = notes.join(' · ');
        toast.hidden = true;
        void toast.offsetWidth;
        toast.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { toast.hidden = true; }, notes.length ? 4500 : 1800);
        renderRecent(data.recent);
    }

    function resetForNext() {
        state.duplicate = null;
        state.checkedCode = '';
        tracking.value = '';
        weight.value = '';
        dims.forEach(function (d) { d.value = ''; });
        renderDimPreview();
        setPhoto(null);
        showError('');
        var ctl = controller();
        if (state.cameraOn && ctl && ctl.isOpen()) {
            state.scanSince = Date.now();
            ctl.resume();
        } else if (window.matchMedia('(min-width: 768px)').matches) {
            tracking.focus();
        }
    }

    saveBtn.addEventListener('click', function () {
        unlockAudio();
        if (state.saving) return;
        var problem = validate();
        if (problem) { showError(problem); beep(false); return; }
        showError('');

        var form = new FormData();
        form.append('service_type', state.service);
        form.append('receive_type', state.type);
        form.append('tracking_external', String(tracking.value || '').trim());
        form.append('intake_weight_lbs', String(weight.value || '').replace(',', '.').trim());
        if (state.type === 'DROPOFF' && dimensionValue()) form.append('dimension', dimensionValue());
        form.append('photo', state.photo, state.photo.name || 'paquete.jpg');

        state.saving = true;
        saveBtn.textContent = 'Guardando…';
        render();
        fetch(STORE_URL, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
            },
            credentials: 'same-origin',
            body: form
        }).then(function (res) {
            return res.json().catch(function () { return {}; }).then(function (data) { return { ok: res.ok, data: data }; });
        }).then(function (r) {
            if (r.data && r.data.destinations) state.destinations = r.data.destinations;
            if (!r.ok) {
                var errors = r.data && r.data.errors;
                if (errors && errors.tracking_external && /ya est[aá] registrado/i.test(errors.tracking_external[0] || '')) {
                    state.duplicate = { tracking: String(tracking.value || '').trim() };
                    state.checkedCode = String(tracking.value || '').replace(/\s+/g, '').toUpperCase();
                    showError('');
                    beep(false);
                    return;
                }
                var first = errors ? errors[Object.keys(errors)[0]] : null;
                showError((first && first[0]) || (r.data && r.data.message) || 'No se pudo guardar.');
                beep(false);
                return;
            }
            beep(true);
            showSaved(r.data);
            resetForNext();
        }).catch(function () {
            showError('Sin conexión. Revise el internet e intente de nuevo.');
            beep(false);
        }).finally(function () {
            state.saving = false;
            saveBtn.textContent = 'Guardar y siguiente';
            render();
        });
    });

    renderRecent(@json($recent));
    render();
    // En el teléfono (con https) la cámara se enciende sola para escanear de una vez.
    if (window.isSecureContext && IS_PHONE) {
        startCamera();
    }
})();
</script>
@endpush
