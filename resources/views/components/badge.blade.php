@props(['t'])
@php
    $c = ['Menunggu Konfirmasi' => 'amber', 'Dikonfirmasi' => 'blue', 'Selesai' => 'green', 'Dibatalkan' => 'red', 'Belum Bayar' => 'red', 'DP' => 'amber', 'Lunas' => 'green', 'Menunggu' => 'amber', 'Diterima' => 'green', 'Disetujui' => 'green', 'Ditolak' => 'red', 'Tampil' => 'green', 'Disembunyikan' => 'gray',
          // Status transaksi VA otomatis (Dibatalkan dan Menunggu sudah ada di atas).
          'Dibayar' => 'green', 'Perlu Ditinjau' => 'red', 'Kedaluwarsa' => 'gray', 'Dikembalikan' => 'blue'][$t] ?? 'gray';
@endphp
<span class="badge b-{{ $c }}">{{ $t }}</span>
