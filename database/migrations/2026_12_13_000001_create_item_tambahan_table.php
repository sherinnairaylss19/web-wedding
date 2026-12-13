<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master item tambahan (add-on) berharga yang bisa dipilih klien sebagai benefit.
 *  - satuan   : 'tetap' (sekali per baris layanan) atau 'per_porsi' (dikali jumlah porsi/box)
 *  - kategori : null = semua layanan; 'Wedding' / 'Catering' = hanya kategori itu
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('item_tambahan', function (Blueprint $t) {
            $t->id();
            $t->string('nama', 150)->unique();
            $t->unsignedBigInteger('harga');
            $t->string('satuan', 20)->default('tetap');
            $t->string('kategori', 20)->nullable();
            $t->boolean('aktif')->default(true);
            $t->unsignedSmallInteger('urutan')->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_tambahan');
    }
};
