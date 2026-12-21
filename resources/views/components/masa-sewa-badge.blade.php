@props(['status'])

@php
    /** @var \App\Support\LeaseStatus $status */
    $soonClass = $status->mendesak ? 'bg-rose-100 text-rose-800' : 'bg-amber-100 text-amber-800';

    [$label, $toneClass] = match (true) {
        $status->isAktif() => ['Aktif · sisa ' . $status->sisaHari . ' hari', 'bg-emerald-50 text-emerald-700'],
        $status->isAkanBerakhir() && $status->sisaHari === 1 => ['Berakhir besok', $soonClass],
        $status->isAkanBerakhir() => ['Berakhir ' . $status->sisaHari . ' hari lagi', $soonClass],
        $status->lewatTanggal && $status->sisaHari === 0 => ['Berakhir hari ini', 'bg-rose-100 text-rose-800'],
        $status->lewatTanggal => ['Lewat ' . abs($status->sisaHari) . ' hari', 'bg-rose-100 text-rose-800'],
        default => ['Sudah berakhir', 'bg-slate-100 text-slate-600'],
    };
@endphp

@once
    <style>
        .ms-badge { display: inline-flex; align-items: center; gap: .375rem; white-space: nowrap; }
        .ms-badge-dot { width: .375rem; height: .375rem; flex-shrink: 0; border-radius: 9999px; background: currentColor; opacity: .75; }
    </style>
@endonce

<span {{ $attributes->merge(['class' => "ms-badge rounded-full px-2.5 py-1 text-[11px] font-bold {$toneClass}"]) }}
      title="Tanggal akhir {{ $status->tanggalAkhir->format('d M Y') }}">
    <span class="ms-badge-dot" aria-hidden="true"></span>{{ $label }}
</span>
