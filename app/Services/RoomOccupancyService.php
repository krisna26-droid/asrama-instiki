<?php

namespace App\Services;

use App\Models\Kamar;
use App\Models\CabangAsrama;
use App\Models\PerpanjanganPenempatan;
use App\Models\PenempatanPenghuni;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class RoomOccupancyService
{
    /** Capacity is checked on half-open calendar intervals [start, end). */
    public function canFit(Kamar $room, Collection $placements, string $start, string $end, ?int $ignoreExtensionId = null): bool
    {
        if (!$room->is_active || $room->status === 'perbaikan' || $room->kapasitas < 1 || $start >= $end) {
            return false;
        }

        $extensionEnds = $this->approvedExtensionEnds($placements, $ignoreExtensionId);
        $events = [[$start, 1], [$end, -1]];
        foreach ($placements as $placement) {
            if ((int) $placement->kamar_id !== (int) $room->id || !in_array($placement->status, ['scheduled', 'active', 'no_show'], true)) {
                continue;
            }

            $existingStart = $placement->tanggal_mulai->toDateString();
            $existingEnd = max($this->effectiveEnd($placement), $extensionEnds[$placement->id] ?? '0000-00-00');
            if ($existingStart >= $end || $existingEnd <= $start) {
                continue;
            }

            $events[] = [max($existingStart, $start), 1];
            $events[] = [min($existingEnd, $end), -1];
        }

        usort($events, static fn (array $a, array $b) => ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]));
        $current = 0;
        foreach ($events as [, $delta]) {
            $current += $delta;
            if ($current > $room->kapasitas) {
                return false;
            }
        }

        return true;
    }

    public function peakConcurrentOccupancy(Collection $placements, ?string $fromDate = null): int
    {
        $fromDate ??= now()->toDateString();
        $extensionEnds = $this->approvedExtensionEnds($placements);
        $events = [];
        foreach ($placements as $placement) {
            if (!in_array($placement->status, ['scheduled', 'active', 'no_show'], true)) {
                continue;
            }
            $start = max($placement->tanggal_mulai->toDateString(), $fromDate);
            $end = max($this->effectiveEnd($placement), $extensionEnds[$placement->id] ?? '0000-00-00');
            if ($end <= $start) {
                continue;
            }
            $events[] = [$start, 1];
            $events[] = [$end, -1];
        }

        usort($events, static fn (array $a, array $b) => ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]));
        $current = $peak = 0;
        foreach ($events as [, $delta]) {
            $current += $delta;
            $peak = max($peak, $current);
        }
        return $peak;
    }

    public function currentCapacitySummary(): array
    {
        return $this->capacitySummaryAt(now()->toDateString());
    }

    public function capacitySummaryByBranch(?string $date = null): array
    {
        if (!Schema::hasTable('cabang_asramas') || !Schema::hasColumn('kamars', 'cabang_asrama_id')) {
            return [];
        }

        $date ??= now()->toDateString();
        return CabangAsrama::query()
            ->where('is_active', true)
            ->with(['kamars' => fn ($query) => $query->where('is_active', true)->where('status', '!=', 'perbaikan')->orderBy('id')])
            ->orderBy('nama')
            ->get()
            ->map(function (CabangAsrama $branch) use ($date): array {
                $summary = $this->capacitySummaryAt($date, $branch->kamars->modelKeys(), (int) $branch->id);
                return [
                    'id' => $branch->id,
                    'kode' => $branch->kode,
                    'nama' => $branch->nama,
                    'alamat' => $branch->alamat,
                    'maps_url' => $branch->maps_url,
                    'telepon' => $branch->telepon,
                    'whatsapp' => $branch->whatsapp,
                    'foto_url' => $branch->foto_url,
                ] + $summary;
            })->all();
    }

    public function capacitySummaryAt(string $date, ?array $onlyRoomIds = null, ?int $branchId = null): array
    {
        if (!Schema::hasTable('kamars')) {
            return $this->unavailableSummary();
        }

        $roomQuery = Kamar::query()->where('status', '!=', 'perbaikan');
        if ($onlyRoomIds !== null) {
            $roomQuery->whereIn('id', $onlyRoomIds);
        }
        if (Schema::hasTable('cabang_asramas') && Schema::hasColumn('kamars', 'cabang_asrama_id')) {
            // Only active, explicitly assigned branches accept new placements.
            $roomQuery->whereHas('cabangAsrama', fn ($branch) => $branch->where('is_active', true));
        }
        if (Schema::hasColumn('kamars', 'is_active')) {
            $roomQuery->where('is_active', true);
        }
        $rooms = $roomQuery->get(['id', 'kapasitas', 'harga_bulanan']);
        $capacity = (int) $rooms->sum('kapasitas');
        $roomIds = $rooms->modelKeys();
        // Tarif per penghuni per bulan; sumber yang sama dengan perhitungan tagihan reservasi & perpanjangan.
        $rates = $rooms->pluck('harga_bulanan')->map(fn ($rate) => (int) $rate)->filter(fn (int $rate) => $rate > 0);
        $rateSummary = [
            'hargaBulananMin' => $rates->isNotEmpty() ? $rates->min() : null,
            'hargaBulananMax' => $rates->isNotEmpty() ? $rates->max() : null,
        ];

        $placementColumns = ['kamar_id', 'status', 'tanggal_mulai', 'tanggal_akhir', 'check_in_at', 'check_out_at', 'user_id'];
        if (!Schema::hasTable('penempatan_penghunis')) {
            return $rateSummary + $this->unavailableSummary($capacity);
        }
        if ($branchId !== null && !Schema::hasColumn('penempatan_penghunis', 'cabang_asrama_id')) {
            return $rateSummary + $this->unavailableSummary($capacity);
        }
        foreach ($placementColumns as $column) {
            if (!Schema::hasColumn('penempatan_penghunis', $column)) {
                return $rateSummary + $this->unavailableSummary($capacity);
            }
        }

        $candidateQuery = PenempatanPenghuni::query()
            ->whereIn('kamar_id', $roomIds)
            ->whereIn('status', ['active', 'completed'])
            ->whereNotNull('check_in_at')
            ->whereDate('tanggal_mulai', '<=', $date);
        if ($branchId !== null) {
            $candidateQuery->where(function ($query) use ($branchId): void {
                $query->where('cabang_asrama_id', $branchId)
                    ->orWhere(function ($legacy) use ($branchId): void {
                        $legacy->whereNull('cabang_asrama_id')
                            ->whereHas('kamar', fn ($room) => $room->where('cabang_asrama_id', $branchId));
                    });
            });
        }
        $candidatePlacements = $candidateQuery->get();
        $occupied = $candidatePlacements
            ->filter(fn ($placement) => $placement->status !== 'active' || !$placement->check_out_at)
            ->filter(fn ($placement) => $placement->tanggal_akhir->toDateString() > $date
                && (!$placement->check_out_at || $placement->check_out_at->toDateString() > $date))
            ->pluck('user_id')->unique()->count();

        $commitmentQuery = PenempatanPenghuni::query()
            ->whereIn('kamar_id', $roomIds)
            ->whereIn('status', ['scheduled', 'active', 'no_show'])
            ->whereDate('tanggal_mulai', '<=', $date);
        if ($branchId !== null) {
            $commitmentQuery->where(function ($query) use ($branchId): void {
                $query->where('cabang_asrama_id', $branchId)
                    ->orWhere(function ($legacy) use ($branchId): void {
                        $legacy->whereNull('cabang_asrama_id')
                            ->whereHas('kamar', fn ($room) => $room->where('cabang_asrama_id', $branchId));
                    });
            });
        }
        $commitments = $commitmentQuery->get();
        $commitmentExtensionEnds = $this->approvedExtensionEnds($commitments);
        $committedBeds = $commitments->filter(function ($placement) use ($date) {
            if ($placement->status === 'no_show') return true;
            if ($placement->tanggal_akhir->toDateString() <= $date) return false;
            return !$placement->check_out_at || $placement->check_out_at->toDateString() > $date;
        })->count();

        // Approved extensions reserve the next interval while payment is being completed.
        $committedBeds += $commitments->filter(function ($placement) use ($date, $commitmentExtensionEnds) {
            if (in_array($placement->status, ['completed', 'cancelled'], true)) return false;
            $extensionEnd = $commitmentExtensionEnds[$placement->id] ?? null;
            return $extensionEnd !== null
                && $placement->tanggal_akhir->toDateString() <= $date
                && $extensionEnd > $date;
        })->count();

        $available = max(0, $capacity - $committedBeds);

        return [
            'schemaReady' => true,
            'totalKapasitas' => $capacity,
            'penghuniAktif' => $occupied,
            'kapasitasTerkomitmen' => $committedBeds,
            'kapasitasTersedia' => $available,
            'persentase' => $capacity > 0 ? round(($occupied / $capacity) * 100) : 0,
            'statusKetersediaan' => $available > 0 ? 'Tersedia' : 'Penuh',
        ] + $rateSummary;
    }

    private function unavailableSummary(int $capacity = 0): array
    {
        return [
            'schemaReady' => false,
            'totalKapasitas' => $capacity,
            'penghuniAktif' => null,
            'kapasitasTerkomitmen' => null,
            'kapasitasTersedia' => null,
            'persentase' => null,
            'statusKetersediaan' => 'Data kapasitas belum tersedia',
            'hargaBulananMin' => null,
            'hargaBulananMax' => null,
        ];
    }

    private function effectiveEnd(PenempatanPenghuni $placement): string
    {
        if ($placement->status === 'no_show') {
            return '9999-12-31';
        }
        $plannedEnd = $placement->tanggal_akhir->toDateString();
        if (!$placement->check_out_at) {
            return $plannedEnd;
        }

        $actualEnd = CarbonImmutable::instance($placement->check_out_at)->toDateString();
        return min($plannedEnd, $actualEnd);
    }

    /** @return array<int, string> approved extensions that currently hold future capacity */
    private function approvedExtensionEnds(Collection $placements, ?int $ignoreExtensionId = null): array
    {
        if ($placements->isEmpty() || !Schema::hasTable('perpanjangan_penempatans')) {
            return [];
        }

        $placementIds = $placements->pluck('id')->filter()->unique()->values();
        if ($placementIds->isEmpty()) {
            return [];
        }

        $query = PerpanjanganPenempatan::query()
            ->whereIn('penempatan_id', $placementIds)
            ->where('status', 'approved');
        if ($ignoreExtensionId !== null) {
            $query->where('id', '<>', $ignoreExtensionId);
        }

        return $query->get(['penempatan_id', 'tanggal_akhir_diajukan'])
            ->groupBy('penempatan_id')
            ->map(fn (Collection $extensions): string => $extensions->max('tanggal_akhir_diajukan')->toDateString())
            ->all();
    }
}
