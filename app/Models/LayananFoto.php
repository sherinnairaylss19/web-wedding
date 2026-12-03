<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LayananFoto extends Model
{
    protected $table = 'layanan_foto';
    protected $guarded = [];

    public function layanan() { return $this->belongsTo(Layanan::class); }

    /** URL foto: URL penuh, id Unsplash (data contoh), atau berkas di storage/public. */
    public function getUrlAttribute(): string
    {
        $f = $this->path;
        if (str_starts_with($f, 'http')) return $f;
        if (str_starts_with($f, 'photo-')) return "https://images.unsplash.com/{$f}?auto=format&fit=crop&w=1000&q=70";
        return asset('storage/' . $f);
    }
}