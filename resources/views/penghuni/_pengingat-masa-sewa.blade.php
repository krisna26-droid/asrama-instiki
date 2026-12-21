{{--
    Pengingat masa sewa untuk penghuni.
    Butuh: $masaSewa (hasil LeaseReminderService::forResident) dan $hasOpenReservation.
--}}
@php
    /** @var \App\Support\LeaseStatus $ms */
    $ms = $masaSewa['status'];
    $msPlacement = $masaSewa['placement'];
    $msExtension = $masaSewa['perpanjangan'];

    $msRoom = 'Kamar ' . ($msPlacement->kamar?->nomor_kamar ?? '—')
        . ($msPlacement->cabangAsrama ? ' · ' . $msPlacement->cabangAsrama->nama : '');
    $msDate = $ms->tanggalAkhir->format('d M Y');
    $msExtensionUrl = route('penghuni.pembayaran.index') . '#perpanjangan';

    $msTone = 'soon';
    $msCta = null;

    if ($ms->isAkanBerakhir()) {
        $msTone = $ms->mendesak ? 'urgent' : 'soon';
        $msTitle = $ms->sisaHari === 1 ? 'Masa sewa berakhir besok' : "Masa sewa berakhir {$ms->sisaHari} hari lagi";
        [$msText, $msCta] = match ($msExtension) {
            \App\Services\LeaseReminderService::PERPANJANGAN_MENUNGGU_PERSETUJUAN => ["{$msRoom}, tanggal akhir {$msDate}. Pengajuan perpanjangan Anda sedang menunggu persetujuan Admin Asrama.", ['Lihat status', $msExtensionUrl]],
            \App\Services\LeaseReminderService::PERPANJANGAN_MENUNGGU_PEMBAYARAN => ["{$msRoom}. Perpanjangan sudah disetujui, unggah bukti pembayaran sebelum {$msDate} agar masa tinggal ikut diperpanjang.", ['Unggah bukti', $msExtensionUrl]],
            \App\Services\LeaseReminderService::PERPANJANGAN_MENUNGGU_VERIFIKASI => ["{$msRoom}. Bukti pembayaran perpanjangan sudah terkirim dan sedang diverifikasi Admin Keuangan.", ['Lihat status', $msExtensionUrl]],
            default => ["{$msRoom}, tanggal akhir {$msDate}. Ajukan perpanjangan sebelum tanggal tersebut bila ingin tetap tinggal.", ['Ajukan perpanjangan', $msExtensionUrl]],
        };
    } elseif ($ms->lewatTanggal) {
        $msTone = 'urgent';
        $msTitle = 'Tanggal akhir masa sewa sudah lewat';
        if ($msExtension === \App\Services\LeaseReminderService::PERPANJANGAN_MENUNGGU_VERIFIKASI) {
            $msText = "{$msRoom}. Pembayaran perpanjangan Anda masih diverifikasi Admin Keuangan; status tinggal mengikuti hasil verifikasi.";
            $msCta = ['Lihat status', $msExtensionUrl];
        } else {
            $msText = "{$msRoom} berakhir {$msDate}. Hubungi Admin Asrama untuk penyelesaian check-out.";
        }
    } else {
        $msTone = 'ended';
        $msTitle = 'Masa sewa sudah berakhir';
        $msText = "{$msRoom} berakhir pada {$msDate}. Jika ingin tinggal kembali, ajukan reservasi baru.";
        if (! $hasOpenReservation) {
            $msCta = ['Ajukan reservasi', route('penghuni.reservasi.index')];
        }
    }
@endphp

@once
    <style>
        .ms-alert { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem 1rem; padding: .875rem 1rem; border: 1px solid; border-left-width: 3px; border-radius: .5rem; }
        .ms-alert-icon { display: flex; width: 2.25rem; height: 2.25rem; flex-shrink: 0; align-items: center; justify-content: center; border-radius: .5rem; }
        .ms-alert-body { min-width: 0; flex: 1 1 16rem; }
        .ms-alert-title { font-size: .875rem; font-weight: 700; }
        .ms-alert-text { margin-top: .125rem; font-size: .8125rem; line-height: 1.25rem; }
        .ms-alert-cta { flex-shrink: 0; border-radius: .5rem; padding: .5rem .875rem; font-size: .8125rem; font-weight: 600; color: #fff; transition: background-color .2s ease; }
        .ms-alert--soon { background: #fffbeb; border-color: #fde68a; border-left-color: #f59e0b; color: #78350f; }
        .ms-alert--soon .ms-alert-icon { background: #fef3c7; color: #b45309; }
        .ms-alert--soon .ms-alert-cta { background: #0f172a; }
        .ms-alert--soon .ms-alert-cta:hover { background: #334155; }
        .ms-alert--urgent { background: #fff1f2; border-color: #fecdd3; border-left-color: #ed1c24; color: #881337; }
        .ms-alert--urgent .ms-alert-icon { background: #ffe4e6; color: #e11d48; }
        .ms-alert--urgent .ms-alert-cta { background: #ed1c24; }
        .ms-alert--urgent .ms-alert-cta:hover { background: #b91c1c; }
        .ms-alert--ended { background: #f8fafc; border-color: #e2e8f0; border-left-color: #94a3b8; color: #334155; }
        .ms-alert--ended .ms-alert-icon { background: #f1f5f9; color: #64748b; }
        .ms-alert--ended .ms-alert-cta { background: #0f172a; }
        .ms-alert--ended .ms-alert-cta:hover { background: #334155; }
    </style>
@endonce

<section class="ms-alert ms-alert--{{ $msTone }}" role="status" aria-live="polite">
    <span class="ms-alert-icon" aria-hidden="true">
        <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
    </span>
    <div class="ms-alert-body">
        <p class="ms-alert-title">{{ $msTitle }}</p>
        <p class="ms-alert-text">{{ $msText }}</p>
    </div>
    @if($msCta)
        <a href="{{ $msCta[1] }}" class="ms-alert-cta">{{ $msCta[0] }}</a>
    @endif
</section>
