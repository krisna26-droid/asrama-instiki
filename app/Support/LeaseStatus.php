<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Hasil perhitungan status masa sewa satu penempatan pada satu tanggal.
 */
final class LeaseStatus
{
    public const AKTIF = 'aktif';
    public const AKAN_BERAKHIR = 'akan_berakhir';
    public const BERAKHIR = 'berakhir';

    public function __construct(
        public readonly string $status,
        /** Selisih hari ke tanggal akhir; negatif bila tanggal akhir sudah lewat. */
        public readonly int $sisaHari,
        public readonly CarbonImmutable $tanggalAkhir,
        public readonly bool $mendesak,
        /** Tanggal akhir sudah lewat tetapi penempatan masih tercatat aktif. */
        public readonly bool $lewatTanggal,
    ) {}

    public function isAktif(): bool
    {
        return $this->status === self::AKTIF;
    }

    public function isAkanBerakhir(): bool
    {
        return $this->status === self::AKAN_BERAKHIR;
    }

    public function isBerakhir(): bool
    {
        return $this->status === self::BERAKHIR;
    }

    /** Status yang perlu ditampilkan sebagai pengingat (bukan sekadar info aktif). */
    public function perluPerhatian(): bool
    {
        return ! $this->isAktif();
    }
}
