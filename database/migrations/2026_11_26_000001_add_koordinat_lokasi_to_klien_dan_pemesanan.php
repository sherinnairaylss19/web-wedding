<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Titik peta untuk alamat klien dan lokasi acara.
 *
 * - klien.alamat_lat / alamat_lng       : titik alamat klien (melengkapi klien.alamat).
 * - pemesanan.lokasi_lat / lokasi_lng   : titik lokasi acara (melengkapi pemesanan.lokasi_acara).
 * - pemesanan.lokasi_detail             : patokan / detail lokasi acara (lantai, ruang, dekat apa, dst).
 *
 * decimal(10,7): rentang lat -90..90 dan lng -180..180 dengan 7 desimal (presisi sekitar 1 cm), cukup dan
 * tidak mengalami galat pembulatan seperti float. Semua kolom nullable karena titik peta bersifat opsional
 * dan pesanan lama tidak punya koordinat.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('klien', function (Blueprint $t) {
            $t->decimal('alamat_lat', 10, 7)->nullable()->after('alamat');
            $t->decimal('alamat_lng', 10, 7)->nullable()->after('alamat_lat');
        });

        Schema::table('pemesanan', function (Blueprint $t) {
            $t->decimal('lokasi_lat', 10, 7)->nullable()->after('lokasi_acara');
            $t->decimal('lokasi_lng', 10, 7)->nullable()->after('lokasi_lat');
            $t->string('lokasi_detail')->nullable()->after('lokasi_lng');
        });
    }

    public function down(): void
    {
        Schema::table('pemesanan', function (Blueprint $t) {
            $t->dropColumn(['lokasi_lat', 'lokasi_lng', 'lokasi_detail']);
        });

        Schema::table('klien', function (Blueprint $t) {
            $t->dropColumn(['alamat_lat', 'alamat_lng']);
        });
    }
};
