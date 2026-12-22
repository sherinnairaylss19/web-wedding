<?php

namespace App\Services\Gateway;

use RuntimeException;

/** Tanda tangan sah, tetapi isi notifikasi tidak dapat dipahami (bukan JSON, status tidak dikenal, nominal bukan angka, dst.). */
class PayloadNotifikasiTidakValid extends RuntimeException
{
}
