<?php

namespace App\Services;

use App\Models\PenempatanPenghuni;
use App\Support\LeaseStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Menghitung pengingat masa sewa langsung dari tabel penempatan.
 *
 * Konvensi tanggal sama dengan RoomOccupancyService dan scheduler
 * asrama:complete-ended-placements: tanggal_akhir bersifat eksklusif, sehingga
 * penempatan dianggap berakhir ketika tanggal_akhir <= hari ini. Karena tidak ada
 * state yang disimpan, pengingat otomatis mengikuti perubahan tanggal akhir
 * (misalnya setelah perpanjangan lunas atau jadwal digeser admin).
 */
class LeaseReminderService
{
    public const PERPANJANGAN_MENUNGGU_PERSETUJUAN = 'menunggu_persetujuan';
    public const PERPANJANGAN_MENUNGGU_PEMBAYARAN = 'menunggu_pembayaran';
    public const PERPANJANGAN_MENUNGGU_VERIFIKASI = 'menunggu_verifikasi';

    public function thresholdDays(): int
    {
        return $this->configDays('hari_sebelum_berakhir', 14, 1, 90);
    }

    public function urgentDays(): int
    {
        return min($this->configDays('hari_mendesak', 3, 0, 90), $this->thresholdDays());
    }

    public function endedVisibleDays(): int
    {
        return $this->configDays('tampilkan_berakhir_selama_hari', 14, 0, 90);
    }

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', now()->toDateString());
    }

    public function describe(PenempatanPenghuni $placement, ?CarbonImmutable $today = null): LeaseStatus
    {
        $today ??= $this->today();
        $end = $this->effectiveEnd($placement);
        $daysLeft = (int) round($today->diffInDays($end, false));

        $closed = in_array($placement->status, ['completed', 'cancelled'], true) || $placement->check_out_at !== null;
        if ($closed) {
            return new LeaseStatus(LeaseStatus::BERAKHIR, $daysLeft, $end, false, false);
        }
        if ($daysLeft <= 0) {
            return new LeaseStatus(LeaseStatus::BERAKHIR, $daysLeft, $end, true, true);
        }
        if ($daysLeft <= $this->thresholdDays()) {
            return new LeaseStatus(LeaseStatus::AKAN_BERAKHIR, $daysLeft, $end, $daysLeft <= $this->urgentDays(), false);
        }

        return new LeaseStatus(LeaseStatus::AKTIF, $daysLeft, $end, false, false);
    }

    /**
     * Penempatan aktif (sudah check-in) yang tanggal akhirnya masuk jendela pengingat,
     * termasuk yang sudah lewat tanggal akhir tetapi belum diselesaikan sistem.
     */
    public function endingSoonQuery(?CarbonImmutable $today = null): Builder
    {
        return $this->scopeEndingSoon(PenempatanPenghuni::query(), $today);
    }

    /** Terapkan kriteria pengingat pada query penempatan yang sudah ada (mis. filter daftar penghuni). */
    public function scopeEndingSoon(Builder $query, ?CarbonImmutable $today = null): Builder
    {
        $today ??= $this->today();

        return $query
            ->where('status', 'active')
            ->whereNotNull('check_in_at')
            ->whereNull('check_out_at')
            ->whereDate('tanggal_akhir', '<=', $today->addDays($this->thresholdDays())->toDateString());
    }

    /**
     * Ringkasan untuk Admin Asrama.
     *
     * @return array{items: Collection<int, array{placement: PenempatanPenghuni, status: LeaseStatus, perpanjangan: ?string}>, akanBerakhir: int, lewatTanggal: int, total: int, ambangHari: int}
     */
    public function adminSummary(int $limit = 6, ?CarbonImmutable $today = null): array
    {
        $today ??= $this->today();
        $todayString = $today->toDateString();

        $lewatTanggal = $this->endingSoonQuery($today)->whereDate('tanggal_akhir', '<=', $todayString)->count();
        $akanBerakhir = $this->endingSoonQuery($today)->whereDate('tanggal_akhir', '>', $todayString)->count();

        $items = $this->endingSoonQuery($today)
            ->with($this->reminderRelations())
            ->orderBy('tanggal_akhir')
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get()
            ->map(fn (PenempatanPenghuni $placement): array => [
                'placement' => $placement,
                'status' => $this->describe($placement, $today),
                'perpanjangan' => $this->extensionState($placement),
            ]);

        return [
            'items' => $items,
            'akanBerakhir' => $akanBerakhir,
            'lewatTanggal' => $lewatTanggal,
            'total' => $akanBerakhir + $lewatTanggal,
            'ambangHari' => $this->thresholdDays(),
        ];
    }

    /**
     * Pengingat untuk satu penghuni. Mengembalikan null bila tidak ada yang perlu ditampilkan.
     *
     * @return array{placement: PenempatanPenghuni, status: LeaseStatus, perpanjangan: ?string}|null
     */
    public function forResident(int $userId, ?CarbonImmutable $today = null): ?array
    {
        $today ??= $this->today();

        $active = PenempatanPenghuni::query()
            ->with($this->reminderRelations())
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->whereNotNull('check_in_at')
            ->whereNull('check_out_at')
            ->orderByDesc('tanggal_akhir')
            ->orderByDesc('id')
            ->first();

        if ($active) {
            return [
                'placement' => $active,
                'status' => $this->describe($active, $today),
                'perpanjangan' => $this->extensionState($active),
            ];
        }

        $visibleDays = $this->endedVisibleDays();
        if ($visibleDays === 0) {
            return null;
        }

        // Penghuni yang sudah punya penempatan berikutnya tidak perlu diingatkan soal masa lalu.
        $hasUpcoming = PenempatanPenghuni::query()
            ->where('user_id', $userId)
            ->whereIn('status', ['scheduled', 'no_show'])
            ->exists();
        if ($hasUpcoming) {
            return null;
        }

        $since = $today->subDays($visibleDays);
        $ended = PenempatanPenghuni::query()
            ->with(['kamar', 'cabangAsrama'])
            ->where('user_id', $userId)
            ->where('status', 'completed')
            ->whereNotNull('check_in_at')
            ->where(function (Builder $query) use ($since): void {
                $query->whereDate('tanggal_akhir', '>=', $since->toDateString())
                    ->orWhere('check_out_at', '>=', $since->toDateTimeString());
            })
            ->orderByDesc('tanggal_akhir')
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->sortByDesc(fn (PenempatanPenghuni $placement) => $this->effectiveEnd($placement)->toDateString())
            ->first();

        if (! $ended || $this->effectiveEnd($ended)->lt($since) || $this->effectiveEnd($ended)->gt($today)) {
            return null;
        }

        return [
            'placement' => $ended,
            'status' => $this->describe($ended, $today),
            'perpanjangan' => null,
        ];
    }

    /** Status perpanjangan yang masih terbuka untuk penempatan ini. */
    public function extensionState(PenempatanPenghuni $placement): ?string
    {
        $extensions = $placement->relationLoaded('perpanjangans')
            ? $placement->perpanjangans
            : $placement->perpanjangans()->whereIn('status', ['pending', 'approved'])->with('pembayarans')->get();

        $open = $extensions
            ->filter(fn ($extension) => in_array($extension->status, ['pending', 'approved'], true))
            ->sortByDesc('id')
            ->first();

        if (! $open) {
            return null;
        }
        if ($open->status === 'pending') {
            return self::PERPANJANGAN_MENUNGGU_PERSETUJUAN;
        }

        return $open->pembayarans->contains('status', 'pending')
            ? self::PERPANJANGAN_MENUNGGU_VERIFIKASI
            : self::PERPANJANGAN_MENUNGGU_PEMBAYARAN;
    }

    private function reminderRelations(): array
    {
        return [
            'user',
            'kamar',
            'cabangAsrama',
            'perpanjangans' => fn ($query) => $query->whereIn('status', ['pending', 'approved'])->with('pembayarans'),
        ];
    }

    private function effectiveEnd(PenempatanPenghuni $placement): CarbonImmutable
    {
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $placement->tanggal_akhir->toDateString());
        if ($placement->check_out_at) {
            $checkOut = CarbonImmutable::createFromFormat('!Y-m-d', $placement->check_out_at->toDateString());
            if ($checkOut->lt($end)) {
                return $checkOut;
            }
        }

        return $end;
    }

    private function configDays(string $key, int $default, int $min, int $max): int
    {
        $value = config("asrama.pengingat_masa_sewa.{$key}", $default);
        if (! is_numeric($value)) {
            return $default;
        }

        return max($min, min($max, (int) $value));
    }
}
