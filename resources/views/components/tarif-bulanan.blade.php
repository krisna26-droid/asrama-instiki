@props([
    'min' => null,
    'max' => null,
])

{{-- Tarif sewa per penghuni per bulan, dari harga_bulanan kamar aktif. Tidak dirender bila belum ada tarif. --}}
@if($min !== null && (int) $min > 0)
    <p {{ $attributes->merge(['class' => 'text-sm text-slate-600']) }}>
        <span class="font-bold text-slate-900">Rp {{ number_format((int) $min, 0, ',', '.') }}@if($max !== null && (int) $max > (int) $min) – Rp {{ number_format((int) $max, 0, ',', '.') }}@endif</span>
        per orang / bulan
    </p>
@endif
