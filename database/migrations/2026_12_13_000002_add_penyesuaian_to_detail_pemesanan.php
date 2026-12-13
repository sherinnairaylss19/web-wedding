<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Selisih harga dari item benefit yang dihapus (negatif) atau add-on yang dipilih (positif).
 * subtotal = jumlah x harga_satuan + penyesuaian. Baris lama bernilai 0.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('detail_pemesanan', function (Blueprint $t) {
            $t->bigInteger('penyesuaian')->default(0)->after('harga_satuan');
        });
    }

    public function down(): void
    {
        Schema::table('detail_pemesanan', function (Blueprint $t) {
            $t->dropColumn('penyesuaian');
        });
    }
};
