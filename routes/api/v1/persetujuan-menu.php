<?php

use App\Http\Controllers\Api\V1\PersetujuanMenuController;
use App\Http\Middleware\IdempotencyKey;
use Illuminate\Support\Facades\Route;

// R-06b-1: hanya baca + keputusan investor. Sengaja tanpa rute ubah/hapus (pengajuan imutabel).
Route::get('persetujuan-menu', [PersetujuanMenuController::class, 'index'])->name('persetujuan-menu.index');
Route::get('persetujuan-menu/{pengajuan}', [PersetujuanMenuController::class, 'show'])->whereNumber('pengajuan')->name('persetujuan-menu.show');
// NFR-07: kirim ulang (jaringan lambat Mini App) mengembalikan respons semula tanpa 409 keputusan ganda.
Route::post('persetujuan-menu/{pengajuan}/keputusan', [PersetujuanMenuController::class, 'keputusan'])
    ->middleware(IdempotencyKey::class)->whereNumber('pengajuan')->name('persetujuan-menu.keputusan');
