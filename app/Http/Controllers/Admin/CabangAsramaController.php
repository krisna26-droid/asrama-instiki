<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CabangAsrama;
use App\Models\Kamar;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class CabangAsramaController extends Controller
{
    private const PHOTO_DIRECTORY = 'asrama/cabang';

    public function index()
    {
        $cabangs = CabangAsrama::query()
            ->with(['kamars' => fn ($query) => $query->orderBy('nomor_kamar')])
            ->orderBy('nama')
            ->paginate(12);

        return view('admin.cabang.index', compact('cabangs'));
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $photoPath = $this->storePhoto($request);

        $attributes = Arr::except($data, ['foto', 'hapus_foto']) + ['is_active' => true];
        if ($photoPath !== null) {
            $attributes['foto_path'] = $photoPath;
        }

        try {
            CabangAsrama::query()->create($attributes);
        } catch (Throwable $exception) {
            $this->deleteManagedPhoto($photoPath);
            throw $exception;
        }

        return back()->with('success', 'Cabang asrama berhasil ditambahkan.');
    }

    public function update(Request $request, CabangAsrama $cabang)
    {
        $data = $this->validated($request, $cabang);
        $newPhotoPath = $this->storePhoto($request);
        $oldPhotoPath = $cabang->foto_path;
        $removePhoto = $newPhotoPath === null && $request->boolean('hapus_foto');

        $attributes = Arr::except($data, ['foto', 'hapus_foto']);
        if ($newPhotoPath !== null) {
            $attributes['foto_path'] = $newPhotoPath;
        } elseif ($removePhoto && $this->photoColumnReady()) {
            $attributes['foto_path'] = null;
        }

        try {
            $cabang->update($attributes);
        } catch (Throwable $exception) {
            $this->deleteManagedPhoto($newPhotoPath);
            throw $exception;
        }

        // File lama baru dihapus setelah data tersimpan, agar tidak ada referensi ke file yang hilang.
        if (($newPhotoPath !== null || $removePhoto) && $oldPhotoPath !== null && $oldPhotoPath !== $newPhotoPath) {
            $this->deleteManagedPhoto($oldPhotoPath);
        }

        return back()->with('success', 'Informasi cabang asrama diperbarui.');
    }

    public function toggle(CabangAsrama $cabang)
    {
        DB::transaction(function () use ($cabang): void {
            // Match allocation order: room rows first, branch row after them.
            Kamar::query()->orderBy('id')->lockForUpdate()->get(['id']);
            $locked = CabangAsrama::query()->whereKey($cabang->id)->lockForUpdate()->firstOrFail();
            if ($locked->is_active) {
                $hasUnresolvedPlacement = \App\Models\PenempatanPenghuni::query()
                    ->whereIn('status', ['scheduled', 'active', 'no_show'])
                    ->where(function ($query) use ($locked): void {
                        $query->where('cabang_asrama_id', $locked->id)
                            ->orWhereHas('kamar', fn ($room) => $room->where('cabang_asrama_id', $locked->id));
                    })
                    ->exists();
                if ($hasUnresolvedPlacement) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'cabang' => 'Cabang tidak dapat dinonaktifkan selama memiliki placement aktif, terjadwal, atau no-show yang belum diselesaikan.',
                    ]);
                }
            }
            $locked->is_active = !$locked->is_active;
            $locked->save();
        }, 3);

        return back()->with('success', 'Status cabang diperbarui. Histori dan placement yang sudah tercatat tetap dipertahankan.');
    }

    private function validated(Request $request, ?CabangAsrama $cabang = null): array
    {
        return $request->validate([
            'kode' => ['required', 'string', 'max:30', Rule::unique('cabang_asramas', 'kode')->ignore($cabang?->id)],
            'nama' => ['required', 'string', 'max:150'],
            'alamat' => ['required', 'string', 'max:5000'],
            'maps_url' => ['nullable', 'url', 'max:2048'],
            'telepon' => ['nullable', 'string', 'max:50'],
            'whatsapp' => ['nullable', 'string', 'max:50'],
            'foto' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:min_width=640,min_height=360'],
            'hapus_foto' => ['nullable', 'boolean'],
        ], [
            'foto.uploaded' => 'Foto cabang gagal diunggah. Pastikan ukurannya tidak melebihi batas unggah server (upload_max_filesize).',
            'foto.image' => 'Foto cabang harus berupa gambar.',
            'foto.mimes' => 'Foto cabang harus berformat JPG, PNG, atau WEBP.',
            'foto.max' => 'Ukuran foto cabang maksimal 5 MB.',
            'foto.dimensions' => 'Resolusi foto cabang minimal 640 × 360 piksel agar tetap tajam setelah dipotong.',
        ]);
    }

    private function storePhoto(Request $request): ?string
    {
        $file = $request->file('foto');
        if ($file === null) {
            return null;
        }

        if (! $this->photoColumnReady()) {
            throw ValidationException::withMessages(['foto' => 'Kolom foto cabang belum tersedia. Jalankan php artisan migrate terlebih dahulu.']);
        }
        if (! $file->isValid()) {
            throw ValidationException::withMessages(['foto' => 'Foto cabang gagal diterima. Silakan pilih ulang file.']);
        }

        $path = $file->storePublicly(self::PHOTO_DIRECTORY, 'public');
        if (! is_string($path) || ! Storage::disk('public')->exists($path)) {
            throw ValidationException::withMessages(['foto' => 'Foto cabang gagal disimpan. Silakan coba kembali.']);
        }

        return $path;
    }

    private function deleteManagedPhoto(?string $path): void
    {
        if ($path !== null && Str::startsWith($path, self::PHOTO_DIRECTORY . '/') && ! Str::contains($path, '..')) {
            Storage::disk('public')->delete($path);
        }
    }

    private function photoColumnReady(): bool
    {
        return Schema::hasColumn('cabang_asramas', 'foto_path');
    }
}
