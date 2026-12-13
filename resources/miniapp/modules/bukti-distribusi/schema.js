// Skema Bukti Distribusi (fitur 13, PBI 13). Kontrak: docs/api/paths/bukti-distribusi.yaml,
// docs/api/components/bukti-distribusi.yaml. Murni (tanpa DOM) agar dapat diuji dengan node --test.
import { buildPayload } from '../../core/schema-helpers.js';
import { noNik } from '../../core/validators.js';
import { tanggalJamWIB, jamWIB } from '../../core/waktu.js';

export const TERLAMBAT_BATAS_MENIT = 15; // config server; hanya untuk teks bantuan

export const STATUS_JADWAL = { menunggu: 'Menunggu', siap: 'Siap', berangkat: 'Berangkat', diterima: 'Diterima', dibatalkan: 'Dibatalkan' };
export const statusJadwalLabel = (v) => STATUS_JADWAL[v] ?? v ?? '-';

/**
 * Jadwal yang boleh dipilih untuk mencatat bukti: HANYA bila server menandai `izin.catat_bukti === true`
 * (AturanCatatBukti; docs/api/peta-hak.md). Fail closed: flag hilang/bukan true = tidak ditampilkan.
 * Klien tidak mengecek status, tanggal, atau petugas. `true` bukan jaminan sukses (server tetap bisa 422).
 */
export function jadwalDapatDipilih(j) {
  return j?.izin?.catat_bukti === true;
}

export const PESAN_TANPA_JADWAL_BUKTI = 'Belum ada jadwal yang bisa dicatat buktinya';

export function jadwalOptionLabel(j) {
  const jam = j.jam_rencana_tiba ? ` · tiba ${String(j.jam_rencana_tiba).slice(0, 5)}` : '';
  return `${j.titik_layanan?.nama ?? `Jadwal #${j.id}`}${jam} · ${Number(j.jumlah_porsi ?? 0).toLocaleString('id-ID')} porsi · ${statusJadwalLabel(j.status)}`;
}

/** Peringatan pra-kirim berdasarkan jadwal terpilih. -> {tone:'danger'|'warn', text} | null. Server tetap otoritas (422). */
export function peringatanJadwal(j) {
  if (!j) return null;
  if (j.status === 'dibatalkan') return { tone: 'danger', text: 'Jadwal ini dibatalkan, bukti tidak dapat dicatat.' };
  if (j.status === 'diterima') return { tone: 'danger', text: 'Bukti untuk jadwal ini sudah dicatat (satu bukti per jadwal).' };
  if (j.status === 'menunggu') return { tone: 'danger', text: 'Jadwal belum siap (masih menunggu). Server akan menolak bukti sampai jadwal berstatus Siap/Berangkat.' };
  if (j.layak_distribusi === false) return { tone: 'danger', text: 'Distribusi ditahan: pemeriksaan mutu terbaru belum Layak. Server akan menolak bukti ini.' };
  if (j.status === 'siap') return { tone: 'warn', text: 'Armada belum berstatus Berangkat. Pastikan makanan sudah tiba di titik layanan sebelum mengirim bukti.' };
  return null;
}

export function terlambatLabel(rec) {
  if (!rec) return '-';
  if (rec.terlambat) return rec.menit_keterlambatan != null ? `Terlambat ${rec.menit_keterlambatan} menit` : 'Terlambat';
  return 'Tepat waktu';
}
export const terlambatBadge = (rec) => (rec?.terlambat ? 'badge-danger' : 'badge-ok');

export function selisihLabel(rec) {
  const s = rec?.selisih_porsi;
  if (s == null || s === 0) return 'Sesuai';
  return s > 0 ? `Kurang ${s} porsi` : `Lebih ${Math.abs(s)} porsi`;
}

/** Validasi porsi diterima terhadap porsi dikirim (jadwal). */
export function validasiPorsi(diterima, dikirim) {
  if (diterima == null || Number.isNaN(diterima)) return '';
  if (!Number.isInteger(diterima) || diterima < 0) return 'Porsi diterima harus bilangan bulat 0 atau lebih.';
  if (dikirim != null && diterima > dikirim) return `Porsi diterima tidak boleh melebihi porsi dikirim (${dikirim}).`;
  return '';
}
export function validasiCatatanSelisih(catatan, diterima, dikirim) {
  if (dikirim != null && diterima != null && diterima < dikirim && !String(catatan ?? '').trim()) return 'Catatan selisih wajib diisi bila porsi diterima kurang dari porsi dikirim.';
  return '';
}

export const MAKS_TOTAL_MULTIPART_BYTES = 6 * 1024 * 1024; // batas total body nginx (6m) & PHP post_max_size (6M)
export const OVERHEAD_MULTIPART_BYTES = 32 * 1024; // cadangan header multipart dan kolom teks
export const MAKS_TOTAL_BERKAS_BUKTI_BYTES = MAKS_TOTAL_MULTIPART_BYTES - OVERHEAD_MULTIPART_BYTES;

function formatUkuranMB(bytes) {
  return `${(Number(bytes) / 1024 / 1024).toFixed(1).replace('.', ',')} MB`;
}

/** Validasi gabungan ukuran berkas foto serah terima + berita acara sebelum POST/PUT multipart dikirim. */
export function validasiTotalUkuranBukti(foto, beritaAcara, maksBytes = MAKS_TOTAL_BERKAS_BUKTI_BYTES) {
  const ukuranFoto = Number(foto?.size) || 0;
  const ukuranBeritaAcara = Number(beritaAcara?.size) || 0;
  const total = ukuranFoto + ukuranBeritaAcara;
  if (ukuranFoto > 0 && ukuranBeritaAcara > 0 && total > maksBytes) {
    return `Total ukuran foto serah terima dan berita acara (${formatUkuranMB(total)}) melebihi batas gabungan 6 MB. Perkecil atau ganti salah satu foto sebelum mengirim.`;
  }
  return '';
}

/**
 * Skema form. jadwalSel = {cur} menyimpan jadwal terpilih (diisi kolom kustom `jadwal_distribusi_id` di index.js).
 * Kolom kustom (jadwal, porsi dikirim, waktu tiba, lokasi) dipasang oleh pemanggil lewat `custom`.
 */
export function buktiFields({ mode, jadwalSel, custom = {} }) {
  const dikirim = () => jadwalSel?.cur?.jumlah_porsi ?? null;
  return [
    ...(mode === 'create' ? [custom.jadwal] : []),
    { name: 'foto', label: 'Foto serah terima', type: 'photo', photoLabel: 'foto serah terima', required: mode === 'create', help: 'Ambil dengan kamera. Foto dikompres otomatis (maks 1600 px, maks 5 MB).' },
    custom.porsiDikirim,
    { name: 'porsi_diterima', label: 'Porsi diterima', type: 'number', required: true, min: 0, step: 1, validate: (v) => validasiPorsi(v, dikirim()) },
    { name: 'nama_pic', label: 'Nama penerima di titik (PIC)', type: 'text', required: true, maxlength: 100, placeholder: 'Mis. Ibu Ani S. (guru piket)', validate: (v) => noNik(v, 'Nama penerima') },
    { name: 'no_berita_acara', label: 'No. berita acara', type: 'text', maxlength: 50 },
    { name: 'catatan_selisih', label: 'Catatan selisih', type: 'textarea', maxlength: 1000, help: 'Wajib bila porsi diterima kurang dari porsi dikirim.', validate: (v, all) => validasiCatatanSelisih(v, all.porsi_diterima, dikirim()) },
    { name: 'catatan', label: 'Catatan', type: 'textarea', maxlength: 2000, placeholder: 'Opsional' },
    custom.waktuTiba,
    { name: 'berita_acara', label: 'Foto berita acara (opsional)', type: 'photo', photoLabel: 'berita acara', help: 'Opsional. Gabungan foto serah terima dan berita acara maksimal 6 MB.', validate: (v, all) => validasiTotalUkuranBukti(all?.foto, v) },
    ...(mode === 'create' ? [custom.lokasi] : []),
  ].filter(Boolean);
}

export const buktiDetailFields = [
  { name: 'titik', label: 'Titik layanan', display: (r) => r.jadwal_distribusi?.titik_layanan?.nama ?? '-' },
  { name: 'tanggal', label: 'Tanggal distribusi', display: (r) => r.jadwal_distribusi?.tanggal_distribusi ?? '-', type: 'date' },
  { name: 'porsi_dikirim', label: 'Porsi dikirim', type: 'number' },
  { name: 'porsi_diterima', label: 'Porsi diterima', type: 'number' },
  { name: 'selisih_porsi', label: 'Selisih', display: (r) => selisihLabel(r) },
  { name: 'nama_pic', label: 'Penerima (PIC)' },
  { name: 'no_berita_acara', label: 'No. berita acara' },
  { name: 'waktu_berangkat', label: 'Berangkat', display: (r) => tanggalJamWIB(r.waktu_berangkat) },
  { name: 'waktu_tiba', label: 'Waktu tiba', display: (r) => tanggalJamWIB(r.waktu_tiba) },
  { name: 'acuan_tiba', label: 'Acuan tiba', display: (r) => (r.acuan_tiba ? jamWIB(r.acuan_tiba) : '-') },
  { name: 'terlambat', label: 'Ketepatan waktu', display: (r) => terlambatLabel(r) },
  { name: 'catatan_selisih', label: 'Catatan selisih' },
  { name: 'catatan', label: 'Catatan' },
  { name: 'dicatat_oleh', label: 'Dicatat oleh', display: (r) => r.dicatat_oleh?.name ?? '-' },
];

/** Payload: foto/berita_acara berupa File (multipart otomatis). lokasi = {latitude, longitude} dari kolom kustom. */
export function buktiPayload(values, { mode } = {}) {
  const v = { ...values, latitude: values.lokasi?.latitude ?? null, longitude: values.lokasi?.longitude ?? null };
  const out = buildPayload(v, {
    keys: ['jadwal_distribusi_id', 'porsi_diterima', 'nama_pic', 'no_berita_acara', 'catatan_selisih', 'catatan', 'latitude', 'longitude', 'foto', 'berita_acara'],
    ints: ['jadwal_distribusi_id', 'porsi_diterima'],
    nums: ['latitude', 'longitude'],
    nullable: ['no_berita_acara', 'catatan_selisih', 'catatan'],
  });
  if (mode === 'update') delete out.jadwal_distribusi_id; // tidak dapat diubah (422)
  return out;
}
