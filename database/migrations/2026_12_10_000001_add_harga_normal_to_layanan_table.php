<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Harga promo di katalog: `harga_normal` adalah harga sebelum diskon (ditampilkan dicoret), opsional.
 * Kolom `harga` tetap harga jual yang dipakai pemesanan dan invoice. Null = paket tanpa diskon.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('layanan', function (Blueprint $t) {
            $t->unsignedBigInteger('harga_normal')->nullable()->after('harga');
        });
    }

    public function down(): void
    {
        Schema::table('layanan', function (Blueprint $t) {
            $t->dropColumn('harga_normal');
        });
    }
};
