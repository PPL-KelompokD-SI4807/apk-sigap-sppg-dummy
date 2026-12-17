<?php

namespace Tests\Browser;

use App\Models\PencairanDana;
use App\Models\Pengeluaran;
use Tests\Browser\Support\KasusDusk;

/** PBI 14, SCRUM-20. */
class Pbi14KeuanganTest extends KasusDusk
{
    public function test_pencairan_dan_pengeluaran_memperlihatkan_nominal_sumber_dan_status(): void
    {
        $pencairan = $this->buat(PencairanDana::factory(), [
            'sumber_dana' => 'Dana Fiktif Dusk',
            'nominal' => 1500000,
            'no_referensi' => 'REF-DUSK-014',
        ]);
        $pengeluaran = $this->buat(Pengeluaran::factory(), [
            'pencairan_dana_id' => $pencairan->id,
            'uraian' => 'Pembelian bahan uji Dusk',
            'nominal' => 125000,
        ]);

        $this->periksaDetail(
            ['/keuangan/pencairan', $pencairan->id, 'Dana Fiktif Dusk', '1.500.000', 'REF-DUSK-014'],
            ['/keuangan/pengeluaran', $pengeluaran->id, 'Pembelian bahan uji Dusk', '125.000', 'Disetujui'],
        );
    }
}
