<?php

namespace App\Services\Gateway;

use RuntimeException;

/** Tanda tangan notifikasi gateway hilang atau tidak cocok: notifikasi ditolak (HTTP 401) dan tidak diproses sama sekali. */
class SignatureTidakValid extends RuntimeException
{
}
