<?php

namespace App\Services\Gateway;

use DateTimeInterface;

/** Hasil penerbitan VA oleh gateway. */
final class HasilBuatVa
{
    public function __construct(
        public readonly string $nomorVa,
        public readonly string $idTransaksiGateway,
        public readonly DateTimeInterface $kedaluwarsaPada,
    ) {}
}
