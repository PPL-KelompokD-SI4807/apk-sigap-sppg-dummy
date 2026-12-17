<?php

namespace App\Models;

use App\Enums\StatusPengajuanPengeluaran;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToSppg;
use App\Models\Concerns\KeputusanSekali;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pengajuan persetujuan pengeluaran ke investor (R-06b-2), snapshot nilai saat diajukan. IMUTABEL:
 * delete ditolak; update hanya satu transisi `diajukan` -> {disetujui, ditolak, dibatalkan} yang
 * menyentuh kolom keputusan saja. Dibuat/diubah hanya lewat PersetujuanPengeluaranService
 * ($fillable kosong). Catatan keputusan (teks bebas) tidak masuk jejak audit.
 */
class PersetujuanPengeluaran extends Model
{
    use Auditable, BelongsToSppg, HasFactory, KeputusanSekali;

    protected $table = 'persetujuan_pengeluarans';

    /** @var list<string> */
    protected $fillable = [];

    /** @var list<string> */
    protected array $auditExclude = ['catatan_keputusan'];

    /** Enum status untuk trait KeputusanSekali (transisi keputusan sekali, delete ditolak). */
    protected const STATUS_KEPUTUSAN = StatusPengajuanPengeluaran::class;

    protected const PESAN_UBAH_DITOLAK = 'Persetujuan pengeluaran tidak boleh diubah selain keputusan pertama.';

    protected const PESAN_HAPUS_DITOLAK = 'Persetujuan pengeluaran tidak boleh dihapus.';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => StatusPengajuanPengeluaran::class,
            'nomor' => 'integer',
            'pengeluaran_versi' => 'integer',
            'nominal' => 'decimal:2',
            'ambang_persetujuan' => 'decimal:2',
            'tanggal' => 'date:Y-m-d',
            'diajukan_pada' => 'datetime',
            'diputuskan_pada' => 'datetime',
        ];
    }

    public function pengeluaran(): BelongsTo
    {
        return $this->belongsTo(Pengeluaran::class)->withTrashed();
    }

    public function pengaju(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diajukan_oleh');
    }

    public function pemutus(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diputuskan_oleh');
    }
}
