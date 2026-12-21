<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Pengingat Masa Sewa
    |--------------------------------------------------------------------------
    |
    | Pengingat dihitung langsung dari tanggal_akhir penempatan setiap kali
    | halaman dibuka, jadi tidak ada data pengingat yang disimpan terpisah.
    |
    | hari_sebelum_berakhir : pengingat mulai tampil N hari sebelum tanggal akhir.
    |                         Default 14 hari memberi waktu untuk alur perpanjangan
    |                         (pengajuan -> persetujuan Admin Asrama -> pembayaran ->
    |                         verifikasi Admin Keuangan) sebelum tanggal akhir.
    | hari_mendesak          : di bawah ambang ini pengingat ditandai mendesak.
    | tampilkan_berakhir_selama_hari : berapa lama status "sudah berakhir" masih
    |                         terlihat di dashboard penghuni setelah masa sewa selesai.
    |
    */

    'pengingat_masa_sewa' => [
        'hari_sebelum_berakhir' => (int) env('ASRAMA_PENGINGAT_HARI', 14),
        'hari_mendesak' => (int) env('ASRAMA_PENGINGAT_HARI_MENDESAK', 3),
        'tampilkan_berakhir_selama_hari' => (int) env('ASRAMA_PENGINGAT_BERAKHIR_HARI', 14),
    ],

];
