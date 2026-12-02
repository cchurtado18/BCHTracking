@extends('layouts.app')

@section('title', 'Recibir paquetes')

@push('styles')
@include('receive.partials.styles')
@endpush

@section('content')
@php
    $air = $destinations['AIR'];
    $sea = $destinations['SEA'];
    $firstName = \Illuminate\Support\Str::of(auth()->user()?->name ?? '')->before(' ');
@endphp
<div class="rcv-page">
    <div class="rcv-desktop-only">
        <x-module-banner section="General" current="Recibir paquetes" title="Recibir paquetes" subtitle="Hoy: {{ $todayCount }} {{ $todayCount === 1 ? 'recibido' : 'recibidos' }}. Los paquetes entran al saco aéreo o al contenedor marítimo que esté abierto.">
            <x-slot:icon>
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 7.5V5.25A1.5 1.5 0 0 1 5.25 3.75H7.5m9 0h2.25a1.5 1.5 0 0 1 1.5 1.5V7.5m0 9v2.25a1.5 1.5 0 0 1-1.5 1.5H16.5m-9 0H5.25a1.5 1.5 0 0 1-1.5-1.5V16.5M7.5 12h9"/></svg>
            </x-slot:icon>
            <x-slot:actions>
                <a href="{{ route('receive.scan') }}" class="mb-btn mb-btn-primary">Recibir paquete</a>
            </x-slot:actions>
        </x-module-banner>
    </div>

    <div class="rcv-mobile-only">
    <h1 class="rcv-hello">Hola{{ $firstName->isNotEmpty() ? ', '.$firstName : '' }}</h1>
    <p class="rcv-today">Hoy: <strong>{{ $todayCount }}</strong> {{ $todayCount === 1 ? 'recibido' : 'recibidos' }}</p>

    <a href="{{ route('receive.scan') }}" class="rcv-primary">
        <svg width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 7.5V5.25A1.5 1.5 0 0 1 5.25 3.75H7.5m9 0h2.25a1.5 1.5 0 0 1 1.5 1.5V7.5m0 9v2.25a1.5 1.5 0 0 1-1.5 1.5H16.5m-9 0H5.25a1.5 1.5 0 0 1-1.5-1.5V16.5M7.5 12h9"/></svg>
        Recibir paquete
    </a>
    </div>

    <div class="rcv-dest-grid">

    <a href="{{ $air['open'] ? route('receive.scan', ['service' => 'AIR']) : $air['url'] }}" class="rcv-dest rcv-dest--air {{ $air['open'] ? '' : 'is-missing' }}">
        <span class="rcv-dest-icon"><svg width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="m3 14 8-3 3-8 2 2-2 7 7 2 2 2-8 1-2 4-2-2 1-4-7-1Z"/></svg></span>
        <span class="rcv-dest-body">
            <p class="rcv-dest-title">Aéreo</p>
            <p class="rcv-dest-meta">{{ $air['open'] ? $air['label'] : $air['empty'] }}</p>
        </span>
        @if($air['open'])<span class="rcv-dest-count">{{ $air['count'] }}</span>@endif
    </a>

    <a href="{{ $sea['open'] ? route('receive.scan', ['service' => 'SEA']) : $sea['url'] }}" class="rcv-dest rcv-dest--sea {{ $sea['open'] ? '' : 'is-missing' }}">
        <span class="rcv-dest-icon"><svg width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M2 18s2.5 3 5 3 4-2 5-2 2.5 2 5 2 5-3 5-3M4 16V9h14v7M8 9l1.5-3h3L14 9"/></svg></span>
        <span class="rcv-dest-body">
            <p class="rcv-dest-title">Marítimo</p>
            <p class="rcv-dest-meta">
                @if(! $sea['open'])
                    {{ $sea['empty'] }}
                @elseif($sea['child_open'])
                    {{ $sea['child_label'] }} · {{ $sea['label'] }}
                @else
                    {{ $sea['label'] }} · sin E-container abierto
                @endif
            </p>
        </span>
        @if($sea['open'])<span class="rcv-dest-count">{{ $sea['container_count'] }}</span>@endif
    </a>

    </div>

    <p class="rcv-section-title">Últimos recibidos</p>
    <ul class="rcv-recent">
        @forelse($recent as $row)
            <li>
                <a href="{{ $row['url'] }}">
                    <span class="rcv-recent-code">{{ $row['tracking'] }}</span>
                    <span class="rcv-tag rcv-tag--{{ $row['target_type'] }}">{{ $row['target_label'] }}</span>
                    <span class="rcv-recent-time">{{ $row['time'] }}</span>
                </a>
            </li>
        @empty
            <li class="rcv-recent-empty">Todavía no hay paquetes recibidos.</li>
        @endforelse
    </ul>
</div>
@include('receive.partials.nav')
@endsection
