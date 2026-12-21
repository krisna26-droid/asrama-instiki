@props([
    'src' => null,
    'nama' => '',
])

@once
    <style>
        /* Media cabang: rasio dan crop seragam (16:10, crop di tengah) di semua halaman */
        .cb-media { position: relative; overflow: hidden; aspect-ratio: 16 / 10; background: #0f172a; }
        .cb-media > img { position: absolute; inset: 0; z-index: 1; width: 100%; height: 100%; object-fit: cover; object-position: center; }
        .cb-ph { position: absolute; inset: 0; display: flex; flex-direction: column; justify-content: space-between; padding: 1rem 1.125rem; background-color: #0f172a; background-image: linear-gradient(rgba(148, 163, 184, .07) 1px, transparent 1px), linear-gradient(90deg, rgba(148, 163, 184, .07) 1px, transparent 1px); background-size: 24px 24px; background-position: -1px -1px; }
        .cb-ph-top { display: flex; align-items: center; gap: .625rem; }
        .cb-ph-bar { width: 1.25rem; height: 2px; background: #ed1c24; }
        .cb-ph-label { font-size: .625rem; font-weight: 700; letter-spacing: .16em; text-transform: uppercase; color: #94a3b8; }
        .cb-ph-icon { width: 2.5rem; height: 2.5rem; align-self: center; color: #475569; }
        .cb-ph-note { font-size: .75rem; color: #94a3b8; }
        .cb-thumb { width: 100%; flex-shrink: 0; }
        .cb-thumb .cb-ph { padding: .625rem .75rem; }
        .cb-thumb .cb-ph-icon { width: 1.75rem; height: 1.75rem; }
        .cb-thumb .cb-ph-label { display: none; }
        @media (min-width: 640px) { .cb-thumb { width: 11rem; } }
    </style>
@endonce

<div {{ $attributes->merge(['class' => 'cb-media']) }}>
    {{-- Placeholder selalu dirender di bawah foto: tampil bila foto belum ada atau gagal dimuat --}}
    <div class="cb-ph" @if($src) aria-hidden="true" @else role="img" aria-label="Foto {{ $nama }} belum tersedia" @endif>
        <div class="cb-ph-top">
            <span class="cb-ph-bar" aria-hidden="true"></span>
            <span class="cb-ph-label">Asrama INSTIKI</span>
        </div>
        <svg class="cb-ph-icon" fill="none" stroke="currentColor" stroke-width="1.3" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 21h19.5m-18-18v18m10.5-18v18m6-13.5V21M6.75 6.75h.75m-.75 3h.75m-.75 3h.75m3-6h.75m-.75 3h.75m-.75 3h.75M6.75 21v-3.375c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125V21M3 3h12m-.75 4.5H21m-3.75 3.75h.008v.008h-.008v-.008zm0 3h.008v.008h-.008v-.008zm0 3h.008v.008h-.008v-.008z"/>
        </svg>
        <span class="cb-ph-note">Foto cabang belum tersedia</span>
    </div>

    @if($src)
        <img src="{{ $src }}" alt="Foto {{ $nama }}" loading="lazy" decoding="async" onerror="this.remove()">
    @endif

    {{-- Slot opsional, dipakai form admin untuk pratinjau foto sebelum diunggah --}}
    {{ $slot }}
</div>
