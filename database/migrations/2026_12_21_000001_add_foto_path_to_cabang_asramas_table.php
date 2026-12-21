<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cabang_asramas')) {
            throw new RuntimeException('cabang_asramas must exist before adding branch photos.');
        }

        // Kolom nullable: cabang lama tetap valid dan memakai placeholder sampai foto diunggah.
        if (! Schema::hasColumn('cabang_asramas', 'foto_path')) {
            Schema::table('cabang_asramas', function (Blueprint $table): void {
                $table->string('foto_path')->nullable()->after('whatsapp');
            });
        }
    }

    public function down(): void
    {
        // Hanya melepas referensi foto; file di storage/app/public/asrama/cabang tidak dihapus.
        if (Schema::hasTable('cabang_asramas') && Schema::hasColumn('cabang_asramas', 'foto_path')) {
            Schema::table('cabang_asramas', function (Blueprint $table): void {
                $table->dropColumn('foto_path');
            });
        }
    }
};
