<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Catatan satu notifikasi gateway yang masuk (isi mentah, hasil verifikasi signature, hasil pemrosesan). Hanya ditulis oleh PembayaranGatewayService. */
class WebhookLog extends Model
{
    protected $table = 'webhook_log';
    protected $guarded = [];
    protected $casts = ['signature_valid' => 'boolean'];

    public function transaksi() { return $this->belongsTo(TransaksiPembayaran::class, 'transaksi_pembayaran_id'); }
}
