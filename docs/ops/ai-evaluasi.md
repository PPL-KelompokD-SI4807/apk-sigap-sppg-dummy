# Evaluasi akurasi Agen AI (NFR-11)

Perintah `php artisan sigap:ai-evaluasi` mengukur seberapa tepat Agen AI memilih tool dan mengisi argumen untuk 100 kasus
teks fiktif berbahasa Indonesia (`tests/ai-eval/kasus.json`, 16 modul, minimal 5 kasus per modul).

**Memanggil LLM sungguhan (kuota penyedia terpakai).** Hanya dijalankan manual di mesin pengembang atau staging; tidak
pernah dijalankan oleh CI maupun scheduler (perintah menolak berjalan bila `CI`/`GITHUB_ACTIONS` terdeteksi di luar tes).

## Prasyarat
- `LLM_PROVIDER` (`openai_compat` atau `anthropic`) dan kunci/URL/model terisi di `.env` server atau mesin pengembang.
  Bila belum, perintah berhenti dengan pesan jelas dan tidak memanggil apa pun. `fake` tidak bermakna untuk evaluasi.
- Basis data dev/staging yang sudah dimigrasi. Basis data produksi tidak disarankan (lihat "Keamanan data").

## Cara menjalankan
```bash
# semua 100 kasus (jeda bawaan AI_EVAL_JEDA_MS = 3000 ms antar-kasus)
php artisan sigap:ai-evaluasi

# dicicil agar kuota gratis (mis. Groq TPM/TPD) cukup: kasus 1-25, lalu 26-50, dst.
php artisan sigap:ai-evaluasi --mulai=1  --batas=25
php artisan sigap:ai-evaluasi --mulai=26 --batas=25 --jeda=5000

# berkas kasus lain
php artisan sigap:ai-evaluasi --berkas=tests/ai-eval/kasus.json

# Uji singkat pada kontainer app staging
docker compose exec -T app sh -c 'test -r tests/ai-eval/kasus.json' && \
  docker compose exec -T app php artisan sigap:ai-evaluasi --batas=3 --jeda=20000 --ulang=1
```

| Opsi | Arti |
|---|---|
| `--mulai=N` | nomor urut kasus pertama (mulai dari 1) |
| `--batas=N` | jumlah kasus maksimum; kosong = sampai akhir |
| `--berkas=` | berkas kasus JSON (relatif terhadap root proyek atau path absolut) |
| `--jeda=ms` | Jeda antarkasus dalam milidetik. Bawaan 3000 dari `AI_EVAL_JEDA_MS`. |
| `--ulang=N` | Jumlah pengulangan maksimum per kasus saat HTTP 429. Bawaan 3. Gunakan 0 untuk mematikan pengulangan. |

Kasus yang tetap gagal setelah pengulangan atau mengalami galat lain seperti timeout dicatat sebagai `galat`. Evaluasi
berlanjut ke kasus berikutnya. Kasus berstatus `galat` dikeluarkan dari penyebut akurasi dan dapat dijalankan ulang dengan
`--mulai` dan `--batas` setelah kuota pulih.

## Keluaran
- Tabel konsol menampilkan jumlah kasus, kasus yang dinilai, galat, dan akurasi per modul serta total. Di bawah tabel,
  konsol menampilkan jumlah pengulangan HTTP 429 dan batas pengulangan per kasus.
- Berkas `storage/app/ai-eval/<Y-m-d_His>.json` berisi `ringkasan`, `kasus`, dan `hasil`. Pada `ringkasan`,
  `ulang_maks_per_kasus` menyimpan batas `--ulang`, `total_ulang` menghitung semua pengulangan yang dijalankan, dan
  `total.dinilai` mencatat jumlah kasus yang masuk perhitungan akurasi. Setiap pengulangan dihitung, termasuk yang berakhir galat.
- Akurasi tool = kasus dengan tool dipilih sama dengan yang diharapkan / kasus dinilai. Akurasi kolom = jumlah kunci
  argumen yang diharapkan yang nilainya cocok / jumlah kunci yang diharapkan (tool salah = 0 kolom cocok). Normalisasi:
  teks trim + huruf kecil, angka numerik, boolean, tanggal `Y-m-d`, jam `H:i`.
- Status kasus: `ok`, `ditolak_penyedia` (penyedia menolak tool call; argumen dari failed_generation dinilai),
  `ditolak_server` (HakModulAi menolak tanpa LLM), `tanpa_tool` (model hanya menjawab teks), `galat`.

## Cara kerja (tanpa menyimpan data)
Tiap kasus: transaksi DB baru -> SPPG + pengguna fiktif dengan peran kasus -> `AiAgentService::handle()` (pipeline yang sama
dengan bot: sanitasi, rate limit, HakModulAi, ToolRegistry per peran, ToolSelector, prompt sistem) -> rollback. LlmClient
dibungkus `PerekamLlmClient`: pilihan tool + argumen model direkam, iterasi sesudahnya dijawab teks tetap tanpa ke penyedia.
Tool tulis hanya membuat `AiDraft` (tidak pernah mengeksekusi aksi) dan ikut di-rollback; tool baca hanya membaca.
Jumlah baris `ai_drafts`, `ai_interactions`, `users`, `sppgs` dibandingkan sebelum/sesudah run (`data_tidak_berubah`).

## Keamanan data
- Kasus hanya berisi data fiktif (tanpa NIK, tanpa nama atau HP sungguhan). Pesan kasus dikirim ke penyedia LLM.
- Kunci API tidak pernah dicetak atau disimpan di berkas hasil. Auto-increment MySQL dapat naik walau baris di-rollback.
- Jangan menambah kasus berisi data sungguhan atau NIK.

## Batas laju penyedia (429)

Kuota gratis Groq menolak permintaan yang terlalu rapat dengan HTTP 429. Pada run 24 November 2026
dengan jeda bawaan 3 detik, **30 dari 50 kasus** ditolak 429. Akurasi yang dilaporkan saat itu (90%)
dihitung dari 20 kasus yang lolos. Kolom `Dinilai` sekarang memperlihatkan penyebut tersebut.

Gunakan opsi berikut untuk mengatur pengulangan dan jeda antarkasus.

- `--ulang` (bawaan 3) mengulang kasus yang ditolak 429, dengan tunggu mundur eksponensial dan
  menghormati header `Retry-After` bila penyedia mengirimkannya. `--ulang=0` mematikannya.
- `--jeda` sebaiknya dinaikkan untuk model besar. Untuk `openai/gpt-oss-120b` di kuota gratis,
  20000 ms terbukti cukup; 3000 ms tidak.

**Saat membaca hasil, periksa kolom Galat lebih dulu.** Akurasi dihitung atas kasus yang tidak galat,
jadi angka akurasi tinggi dengan galat banyak berarti sampelnya kecil, bukan modelnya bagus.
