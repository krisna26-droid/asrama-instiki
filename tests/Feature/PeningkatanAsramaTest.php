<?php

namespace Tests\Feature;

use App\Models\CabangAsrama;
use App\Models\Kamar;
use App\Models\PenempatanPenghuni;
use App\Models\PerpanjanganPenempatan;
use App\Models\Reservasi;
use App\Models\User;
use App\Services\LeaseReminderService;
use App\Support\LeaseStatus;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Cakupan: ringkasan ketersediaan di landing page, pengingat masa sewa,
 * dan foto cabang asrama.
 */
class PeningkatanAsramaTest extends TestCase
{
    use RefreshDatabase;

    private const HARI_INI = '2026-12-21';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse(self::HARI_INI . ' 10:00:00'));
        config([
            'asrama.pengingat_masa_sewa.hari_sebelum_berakhir' => 14,
            'asrama.pengingat_masa_sewa.hari_mendesak' => 3,
            'asrama.pengingat_masa_sewa.tampilkan_berakhir_selama_hari' => 14,
        ]);
    }

    /* ------------------------------------------------------------------
     | 1. Landing page: ringkasan ketersediaan
     * ------------------------------------------------------------------ */

    public function test_landing_menampilkan_ringkasan_ketersediaan_dari_database(): void
    {
        $cabang = $this->cabang();
        $kamarA = $this->kamar($cabang, '101', 3);
        $this->kamar($cabang, '102', 3);
        $penghuni = $this->penghuni('Rahasia Penghuni');
        $this->penempatan($penghuni, $kamarA, $this->hari(-10), $this->hari(50));

        $response = $this->get('/')->assertOk();

        $response->assertSee('Tempat tersedia');
        $response->assertSee('<dd class="hero-stat-value">5</dd>', false);
        $response->assertSee('<dd class="hero-stat-value">1</dd>', false);
        $response->assertSee('dari 6 kapasitas tempat tidur');
        $response->assertSee('Masih ada tempat kosong');
        // Widget lama di pojok hero sudah tidak ada dan label lama tidak menyesatkan lagi.
        $response->assertDontSee('Kamar Tersedia');
        // Data pribadi penghuni tidak pernah tampil di halaman publik.
        $response->assertDontSee('Rahasia Penghuni');
    }

    public function test_landing_mengikuti_perubahan_data_dan_status_penuh(): void
    {
        $cabang = $this->cabang();
        $kamar = $this->kamar($cabang, '101', 2);
        $this->get('/')->assertSee('<dd class="hero-stat-value">2</dd>', false);

        $this->penempatan($this->penghuni(), $kamar, $this->hari(-5), $this->hari(30));
        $this->penempatan($this->penghuni(), $kamar, $this->hari(-5), $this->hari(30));

        $this->get('/')
            ->assertSee('<dd class="hero-stat-value">0</dd>', false)
            ->assertSee('Kapasitas sedang penuh');
    }

    public function test_landing_mengabaikan_kamar_di_cabang_nonaktif(): void
    {
        $aktif = $this->cabang(['kode' => 'AKTIF-01']);
        $nonaktif = $this->cabang(['kode' => 'TUTUP-01', 'is_active' => false]);
        $this->kamar($aktif, '101', 3);
        $this->kamar($nonaktif, '201', 4);

        $this->get('/')
            ->assertSee('dari 3 kapasitas tempat tidur')
            ->assertSee('<dd class="hero-stat-value">1</dd>', false); // 1 cabang aktif
    }

    public function test_landing_menampilkan_biaya_sewa_dari_harga_kamar(): void
    {
        $cabang = $this->cabang(['nama' => 'Asrama Renon']);
        $this->kamar($cabang, '101', 3, 300000);
        $this->kamar($cabang, '102', 3, 300000);
        // Kamar di cabang nonaktif tidak ikut menentukan tarif publik.
        $this->kamar($this->cabang(['kode' => 'TUTUP-01', 'is_active' => false]), '901', 3, 150000);

        $this->get('/')->assertOk()
            ->assertSee('Biaya sewa')
            ->assertSee('<span class="hero-stat-unit">Rp</span>300.000', false)
            ->assertSee('per orang setiap bulan')
            ->assertDontSee('150.000');

        // Tarif mengikuti data kamar: bila ada beberapa tarif, tampil "mulai" dan rentang per cabang.
        Kamar::query()->where('nomor_kamar', '102')->update(['harga_bulanan' => 450000]);
        $this->get('/')->assertOk()
            ->assertSee('<span class="hero-stat-unit">mulai Rp</span>300.000', false)
            ->assertSee('Rp 300.000 – Rp 450.000');
        $this->get('/asrama/detail')->assertOk()->assertSee('Rp 300.000 – Rp 450.000');
    }

    public function test_biaya_sewa_tidak_ditampilkan_bila_tarif_belum_diatur(): void
    {
        $this->kamar($this->cabang(), '101', 3, 0);

        $this->get('/')->assertOk()->assertDontSee('Biaya sewa')->assertDontSee('per orang / bulan');
    }

    /* ------------------------------------------------------------------
     | 2. Pengingat masa sewa
     * ------------------------------------------------------------------ */

    public function test_status_masa_sewa_untuk_berbagai_tanggal(): void
    {
        $service = app(LeaseReminderService::class);
        $kamar = $this->kamar($this->cabang(), '101', 6);

        $cases = [
            [40, LeaseStatus::AKTIF, false, false],
            [15, LeaseStatus::AKTIF, false, false],
            [14, LeaseStatus::AKAN_BERAKHIR, false, false],
            [4, LeaseStatus::AKAN_BERAKHIR, false, false],
            [3, LeaseStatus::AKAN_BERAKHIR, true, false],
            [1, LeaseStatus::AKAN_BERAKHIR, true, false],
            [0, LeaseStatus::BERAKHIR, true, true],
            [-2, LeaseStatus::BERAKHIR, true, true],
        ];

        foreach ($cases as [$offset, $expected, $urgent, $overdue]) {
            $placement = $this->penempatan($this->penghuni(), $kamar, $this->hari(-30), $this->hari($offset));
            $status = $service->describe($placement->fresh());

            $this->assertSame($expected, $status->status, "Offset {$offset} hari");
            $this->assertSame($offset, $status->sisaHari, "Sisa hari offset {$offset}");
            $this->assertSame($urgent, $status->mendesak, "Mendesak offset {$offset}");
            $this->assertSame($overdue, $status->lewatTanggal, "Lewat tanggal offset {$offset}");
        }

        $completed = $this->penempatan($this->penghuni(), $kamar, $this->hari(-40), $this->hari(-3), 'completed');
        $this->assertTrue($service->describe($completed->fresh())->isBerakhir());
        $this->assertFalse($service->describe($completed->fresh())->lewatTanggal);

        $checkedOut = $this->penempatan($this->penghuni(), $kamar, $this->hari(-20), $this->hari(20), 'completed');
        $checkedOut->forceFill(['check_out_at' => now()->subDays(2)])->save();
        $status = $service->describe($checkedOut->fresh());
        $this->assertTrue($status->isBerakhir());
        $this->assertSame($this->hari(-2), $status->tanggalAkhir->toDateString());
    }

    public function test_ambang_pengingat_dapat_diatur_lewat_konfigurasi(): void
    {
        $kamar = $this->kamar($this->cabang(), '101');
        $placement = $this->penempatan($this->penghuni(), $kamar, $this->hari(-10), $this->hari(10));

        config(['asrama.pengingat_masa_sewa.hari_sebelum_berakhir' => 7]);
        $this->assertTrue(app(LeaseReminderService::class)->describe($placement->fresh())->isAktif());

        config(['asrama.pengingat_masa_sewa.hari_sebelum_berakhir' => 'bukan-angka']);
        $this->assertSame(14, app(LeaseReminderService::class)->thresholdDays());
    }

    public function test_penghuni_melihat_pengingat_miliknya_saja(): void
    {
        $kamar = $this->kamar($this->cabang(['nama' => 'Asrama Renon']), '207');
        $pemilik = $this->penghuni('Penghuni Pemilik');
        $lain = $this->penghuni('Penghuni Lain');
        $this->penempatan($pemilik, $kamar, $this->hari(-25), $this->hari(5));

        $this->actingAs($pemilik)->get('/dashboard')
            ->assertOk()
            ->assertSee('Masa sewa berakhir 5 hari lagi')
            ->assertSee('Kamar 207 · Asrama Renon')
            ->assertSee('26 Dec 2026')
            ->assertSee('Ajukan perpanjangan')
            ->assertSee(route('penghuni.pembayaran.index') . '#perpanjangan', false);

        $this->actingAs($lain)->get('/dashboard')
            ->assertOk()
            ->assertDontSee('Masa sewa berakhir')
            ->assertDontSee('Kamar 207');
    }

    public function test_penghuni_dengan_masa_sewa_panjang_hanya_melihat_indikator_ringan(): void
    {
        $penghuni = $this->penghuni();
        $this->penempatan($penghuni, $this->kamar($this->cabang(), '101'), $this->hari(-5), $this->hari(40));

        $this->actingAs($penghuni)->get('/dashboard')
            ->assertOk()
            ->assertDontSee('ms-alert--', false)
            ->assertSee('Aktif · sisa 40 hari');
    }

    public function test_pesan_pengingat_mengikuti_status_perpanjangan(): void
    {
        $penghuni = $this->penghuni();
        $placement = $this->penempatan($penghuni, $this->kamar($this->cabang(), '101'), $this->hari(-25), $this->hari(2));
        $extension = $this->perpanjangan($placement, 'pending');

        $this->actingAs($penghuni)->get('/dashboard')
            ->assertSee('Masa sewa berakhir 2 hari lagi')
            ->assertSee('menunggu persetujuan Admin Asrama')
            ->assertSee('ms-alert--urgent', false);

        $extension->forceFill(['status' => 'approved'])->save();
        $this->actingAs($penghuni)->get('/dashboard')
            ->assertSee('Perpanjangan sudah disetujui')
            ->assertSee('Unggah bukti');
    }

    public function test_penghuni_diberi_tahu_masa_sewa_yang_baru_berakhir(): void
    {
        $penghuni = $this->penghuni();
        $kamar = $this->kamar($this->cabang(), '101');
        $this->penempatan($penghuni, $kamar, $this->hari(-33), $this->hari(-3), 'completed');

        $this->actingAs($penghuni)->get('/dashboard')
            ->assertOk()
            ->assertSee('Masa sewa sudah berakhir')
            ->assertSee('ms-alert--ended', false);

        // Di luar jendela tampil (14 hari), pengingat tidak lagi ditampilkan.
        $this->travelTo(CarbonImmutable::parse(self::HARI_INI . ' 10:00:00')->addDays(20));
        $this->actingAs($penghuni)->get('/dashboard')->assertDontSee('Masa sewa sudah berakhir');
    }

    public function test_admin_asrama_melihat_daftar_masa_sewa_segera_berakhir(): void
    {
        $cabang = $this->cabang(['nama' => 'Asrama Sanur']);
        $kamar = $this->kamar($cabang, '305', 6);
        $this->penempatan($this->penghuni('Budi Hampir Habis'), $kamar, $this->hari(-20), $this->hari(6));
        $this->penempatan($this->penghuni('Sari Lewat Tanggal'), $kamar, $this->hari(-30), $this->hari(-1));
        $this->penempatan($this->penghuni('Dewi Masih Lama'), $kamar, $this->hari(-5), $this->hari(60));

        $dashboard = $this->actingAs($this->staf('admin_asrama'))->get('/admin/dashboard')
            ->assertOk()
            ->assertSee('Masa Sewa Segera Berakhir')
            ->assertSee('1 penghuni sudah melewati tanggal akhir')
            ->assertDontSee('Sistem Asrama Aktif');
        // Nama penghuni juga muncul di tabel reservasi terbaru, jadi periksa panel pengingat saja.
        $panel = Str::between($dashboard->getContent(), 'id="pengingat-masa-sewa-title"', '<!-- Distribution Card -->');
        $this->assertStringContainsString('Budi Hampir Habis', $panel);
        $this->assertStringContainsString('Sari Lewat Tanggal', $panel);
        $this->assertStringNotContainsString('Dewi Masih Lama', $panel);
        $this->assertLessThan(strpos($panel, 'Budi Hampir Habis'), strpos($panel, 'Sari Lewat Tanggal'));
        $this->assertStringContainsString('Belum ada pengajuan perpanjangan', $panel);

        $this->actingAs($this->staf('admin_asrama'))->get('/admin/penghuni?status=ending')
            ->assertOk()
            ->assertSeeInOrder(['Sari Lewat Tanggal', 'Budi Hampir Habis'])
            ->assertDontSee('Dewi Masih Lama')
            ->assertSee('Berakhir 6 hari lagi');

        $this->actingAs($this->staf('admin_asrama'))->get('/admin/penghuni')
            ->assertOk()
            ->assertSee('Dewi Masih Lama')
            ->assertSee('Aktif · sisa 60 hari');
    }

    public function test_hak_akses_role_tetap_berlaku(): void
    {
        $this->get('/admin/dashboard')->assertRedirect('/login');
        $this->get('/')->assertOk();
        $this->get('/asrama/detail')->assertOk();

        $penghuni = $this->penghuni();
        $keuangan = $this->staf('admin_keuangan');

        $this->actingAs($penghuni)->get('/admin/dashboard')->assertForbidden();
        $this->actingAs($penghuni)->get('/admin/penghuni?status=ending')->assertForbidden();
        $this->actingAs($keuangan)->get('/admin/dashboard')->assertForbidden();
        $this->actingAs($keuangan)->get('/dashboard')->assertForbidden();
        $this->actingAs($keuangan)->get('/keuangan/dashboard')->assertOk();
        $this->actingAs($this->staf('admin_asrama'))->get('/dashboard')->assertForbidden();
        $this->actingAs($this->staf('admin_asrama'))->get('/admin/cabang-asrama')->assertOk();
    }

    public function test_halaman_pembayaran_penghuni_menampilkan_sisa_masa_sewa(): void
    {
        $penghuni = $this->penghuni();
        $this->penempatan($penghuni, $this->kamar($this->cabang(), '101'), $this->hari(-20), $this->hari(9));

        $this->actingAs($penghuni)->get('/penghuni/pembayaran')
            ->assertOk()
            ->assertSee('id="perpanjangan"', false)
            ->assertSee('Berakhir 9 hari lagi');
    }

    /* ------------------------------------------------------------------
     | 3. Foto cabang
     * ------------------------------------------------------------------ */

    public function test_admin_mengunggah_foto_cabang_dan_tampil_di_halaman_publik(): void
    {
        Storage::fake('public');
        $admin = $this->staf('admin_asrama');

        $this->actingAs($admin)->post('/admin/cabang-asrama', [
            'kode' => 'RENON-01',
            'nama' => 'Asrama Renon',
            'alamat' => 'Jl. Tukad Badung',
            'foto' => UploadedFile::fake()->image('renon.jpg', 1280, 800),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $cabang = CabangAsrama::query()->where('kode', 'RENON-01')->firstOrFail();
        $this->assertNotNull($cabang->foto_path);
        $this->assertStringStartsWith('asrama/cabang/', $cabang->foto_path);
        Storage::disk('public')->assertExists($cabang->foto_path);

        $this->get('/')->assertOk()->assertSee($cabang->foto_url, false)->assertSee('alt="Foto Asrama Renon"', false);
        $this->get('/asrama/detail')->assertOk()->assertSee($cabang->foto_url, false);
        $this->actingAs($admin)->get('/admin/cabang-asrama')->assertOk()->assertSee($cabang->foto_url, false);
    }

    public function test_cabang_tanpa_foto_memakai_placeholder(): void
    {
        $this->cabang(['nama' => 'Asrama Tanpa Foto']);

        $this->get('/')->assertOk()
            ->assertSee('Foto cabang belum tersedia')
            ->assertSee('aria-label="Foto Asrama Tanpa Foto belum tersedia"', false);
        $this->get('/asrama/detail')->assertOk()->assertSee('Foto cabang belum tersedia');
    }

    public function test_ganti_dan_hapus_foto_cabang_membersihkan_file_lama(): void
    {
        Storage::fake('public');
        $admin = $this->staf('admin_asrama');
        $cabang = $this->cabang();
        $payload = ['kode' => $cabang->kode, 'nama' => $cabang->nama, 'alamat' => $cabang->alamat];

        $this->actingAs($admin)->put("/admin/cabang-asrama/{$cabang->id}", $payload + [
            'foto' => UploadedFile::fake()->image('lama.jpg', 1000, 625),
        ])->assertSessionHasNoErrors();
        $fotoLama = $cabang->fresh()->foto_path;
        Storage::disk('public')->assertExists($fotoLama);

        $this->actingAs($admin)->put("/admin/cabang-asrama/{$cabang->id}", $payload + [
            'foto' => UploadedFile::fake()->image('baru.png', 1600, 1000),
        ])->assertSessionHasNoErrors();
        $fotoBaru = $cabang->fresh()->foto_path;
        $this->assertNotSame($fotoLama, $fotoBaru);
        Storage::disk('public')->assertMissing($fotoLama);
        Storage::disk('public')->assertExists($fotoBaru);

        // Edit data lain tanpa file tidak menyentuh foto.
        $this->actingAs($admin)->put("/admin/cabang-asrama/{$cabang->id}", ['nama' => 'Nama Baru'] + $payload)->assertSessionHasNoErrors();
        $this->assertSame($fotoBaru, $cabang->fresh()->foto_path);

        $this->actingAs($admin)->put("/admin/cabang-asrama/{$cabang->id}", $payload + ['hapus_foto' => '1'])->assertSessionHasNoErrors();
        $this->assertNull($cabang->fresh()->foto_path);
        Storage::disk('public')->assertMissing($fotoBaru);
    }

    public function test_validasi_foto_cabang(): void
    {
        Storage::fake('public');
        $admin = $this->staf('admin_asrama');
        $cabang = $this->cabang();
        $payload = ['kode' => $cabang->kode, 'nama' => $cabang->nama, 'alamat' => $cabang->alamat];

        $this->actingAs($admin)->put("/admin/cabang-asrama/{$cabang->id}", $payload + [
            'foto' => UploadedFile::fake()->create('brosur.pdf', 200, 'application/pdf'),
        ])->assertSessionHasErrors('foto');

        $this->actingAs($admin)->put("/admin/cabang-asrama/{$cabang->id}", $payload + [
            'foto' => UploadedFile::fake()->image('kecil.jpg', 320, 200),
        ])->assertSessionHasErrors('foto');

        $this->assertNull($cabang->fresh()->foto_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_hanya_admin_asrama_yang_bisa_mengubah_foto_cabang(): void
    {
        Storage::fake('public');
        $cabang = $this->cabang();
        $payload = ['kode' => $cabang->kode, 'nama' => $cabang->nama, 'alamat' => $cabang->alamat,
            'foto' => UploadedFile::fake()->image('x.jpg', 1280, 800)];

        $this->actingAs($this->penghuni())->put("/admin/cabang-asrama/{$cabang->id}", $payload)->assertForbidden();
        $this->actingAs($this->staf('admin_keuangan'))->put("/admin/cabang-asrama/{$cabang->id}", $payload)->assertForbidden();
        $this->assertNull($cabang->fresh()->foto_path);
    }

    /* ------------------------------------------------------------------
     | Helper data uji
     * ------------------------------------------------------------------ */

    private function hari(int $offset): string
    {
        return CarbonImmutable::parse(self::HARI_INI)->addDays($offset)->toDateString();
    }

    private function cabang(array $attributes = []): CabangAsrama
    {
        return CabangAsrama::query()->create($attributes + [
            'kode' => 'CBG-' . Str::upper(Str::random(5)),
            'nama' => 'Asrama Uji',
            'alamat' => 'Jl. Uji No. 1',
            'is_active' => true,
        ]);
    }

    private function kamar(CabangAsrama $cabang, string $nomor, int $kapasitas = 3, int $harga = 850000): Kamar
    {
        return Kamar::query()->create([
            'nomor_kamar' => $nomor,
            'cabang_asrama_id' => $cabang->id,
            'blok' => 'A',
            'lantai' => 1,
            'kategori' => 'putra',
            'kapasitas' => $kapasitas,
            'terisi' => 0,
            'harga_bulanan' => $harga,
            'status' => 'tersedia',
            'is_active' => true,
        ]);
    }

    private function penghuni(string $nama = 'Penghuni Uji'): User
    {
        return User::factory()->create(['nama' => $nama, 'role' => 'penghuni', 'jenis_kelamin' => 'putra']);
    }

    private function staf(string $role): User
    {
        return User::factory()->create(['role' => $role]);
    }

    private function penempatan(User $user, Kamar $kamar, string $mulai, string $akhir, string $status = 'active'): PenempatanPenghuni
    {
        $reservasi = Reservasi::query()->create([
            'kode_reservasi' => 'RSV-' . Str::upper(Str::random(8)),
            'user_id' => $user->id,
            'kamar_id' => $kamar->id,
            'cabang_asrama_id' => $kamar->cabang_asrama_id,
            'tanggal_pengajuan' => $mulai,
            'durasi_sewa' => '1 Bulan',
            'durasi_bulan' => 1,
            'status' => $status === 'completed' ? 'completed' : 'approved',
        ]);

        return PenempatanPenghuni::query()->create([
            'reservasi_id' => $reservasi->id,
            'user_id' => $user->id,
            'kamar_id' => $kamar->id,
            'cabang_asrama_id' => $kamar->cabang_asrama_id,
            'tanggal_mulai' => $mulai,
            'tanggal_akhir' => $akhir,
            'status' => $status,
            'check_in_at' => CarbonImmutable::parse($mulai . ' 09:00:00'),
        ]);
    }

    private function perpanjangan(PenempatanPenghuni $placement, string $status): PerpanjanganPenempatan
    {
        return PerpanjanganPenempatan::query()->create([
            'penempatan_id' => $placement->id,
            'user_id' => $placement->user_id,
            'tanggal_akhir_sebelum' => $placement->tanggal_akhir->toDateString(),
            'tanggal_akhir_diajukan' => $placement->tanggal_akhir->addMonthNoOverflow()->toDateString(),
            'durasi_bulan' => 1,
            'tarif_bulanan' => 850000,
            'jumlah_tagihan' => 850000,
            'status' => $status,
            'diajukan_at' => now(),
        ]);
    }
}
