<?php

namespace App\Models;

use App\Enums\StatusPengajuanMenu;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToSppg;
use App\Models\Concerns\KeputusanSekali;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pengajuan persetujuan menu ke investor dengan snapshot harga (R-06b-1). IMUTABEL:
 * - delete selalu ditolak (tanpa soft delete);
 * - update hanya boleh satu transisi `diajukan` -> {disetujui, ditolak, perlu_revisi, dibatalkan}
 *   yang menyentuh kolom keputusan saja. Snapshot (rincian, biaya, porsi, versi) tidak pernah berubah.
 * Dibuat/diubah hanya lewat PersetujuanMenuService (tidak ada mass assignment: $fillable kosong).
 *
 * @property array<string, mixed> $rincian
 */
class PengajuanMenu extends Model
{
    use Auditable, BelongsToSppg, HasFactory, KeputusanSekali;

    protected $table = 'pengajuan_menus';

    /** @var list<string> */
    protected $fillable = [];

    /** Catatan keputusan (teks bebas) tidak masuk jejak audit (sama dengan PersetujuanPengeluaran). @var list<string> */
    protected array $auditExclude = ['catatan_keputusan'];

    /** Enum status untuk trait KeputusanSekali (transisi keputusan sekali, delete ditolak). */
    protected const STATUS_KEPUTUSAN = StatusPengajuanMenu::class;

    protected const PESAN_UBAH_DITOLAK = 'Pengajuan menu tidak boleh diubah selain keputusan pertama.';

    protected const PESAN_HAPUS_DITOLAK = 'Pengajuan menu tidak boleh dihapus.';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => StatusPengajuanMenu::class,
            'rincian' => 'array',
            'menu_versi' => 'integer',
            'jumlah_porsi' => 'integer',
            'nomor' => 'integer',
            'biaya_per_porsi' => 'decimal:2',
            'total_biaya' => 'decimal:2',
            'diajukan_pada' => 'datetime',
            'diputuskan_pada' => 'datetime',
        ];
    }

    public function menu(): BelongsTo
    {
        return $this->belongsTo(Menu::class)->withTrashed();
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
