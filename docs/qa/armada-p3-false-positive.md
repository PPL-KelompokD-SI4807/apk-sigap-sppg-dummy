# Armada P3 — False Positive (develop segar 28bf2b9, 17 Des 2026)

Basis: branch lokal `refactor/armada-p3` dari `develop` 28bf2b9 (merge PR #230), worktree `~/workspace/ppl-sigap/wt-armada`, bersih, tanpa sisa refactor PR #231 (sudah ditutup/dicancel).

## Temuan analyzer (Code Smell Explorer, scope 971 file PHP, 797 class, total 1.812: P1 0/P2 120/P3 483/P4 620/P5 589)

`App\Models\Armada` (`app/Models/Armada.php`, 43 baris) hanya punya **1 temuan**:

- **P3 `shotgun-surgery`**, confidence **low**, base priority 4 dinaikkan ke P3: *"raised one level: class is central (fan-in 19)"*, evidence: *"19 analysed classes depend on it"*.

Metrik kelasnya sehat: SLOC 23, NOM 2, WMC 2, max CC 1, LCOM4 1, duplikasi 0%, DIT 1.

## Kenapa false-positive

Detector `shotgun-surgery` di analyzer adalah proxy fan-in murni (`smells.py::_cross_class`): temuan muncul bila `ca >= 12`, tanpa melihat apakah perubahan Armada benar-benar menyebar. Armada adalah Eloquent Model inti PBI 12 (Armada & Pengemudi); 19 pemakainya sah dan berlapis wajar:

- HTTP: `ArmadaController`, `ArmadaRequest`, `StoreArmadaRequest`, `UpdateArmadaRequest`
- Relasi model: `JadwalDistribusi`, `Sppg`
- Service: `CatalogDefinitions` (AI), `JenisReferensi` (AI), `PengisiDataUji`, `DistributionScheduleService`
- `DemoSeeder`
- Tests: `Pbi12ArmadaPengemudiTest`, `DrafStandarGiziHapusTest`, `AuditModulMasterTest`, `JadwalDistribusiTest`, `ArmadaTest`, `NonInvestorRouteSweepTest`, `SchemaTest`, `LayarBacaTestCase`

Menurunkan fan-in 19 → <12 berarti memutus ≥8 pemakai sah atau menambah lapisan indirection palsu (repository/facade pembungkus model) — itu merusak desain Laravel demi angka analyzer, bukan refactor. Kelasnya sendiri kecil, kohesif, tanpa duplikasi.

## Tindakan & audit

- Kode **tidak diubah** (tidak ada fix sah yang menurunkan fan-in tanpa indirection palsu). Tidak ada commit/push/PR.
- Analyzer sesudah: identik (tidak ada perubahan kode) — total 1.812, Armada tetap 1× P3 shotgun-surgery false-positive.
- Pint `app/Models/Armada.php`: **PASS** (1 file).
- `tests/Feature/Master/ArmadaTest.php`: **OK 23 tests / 208 assertions** (PHP 8.4.13, sqlite :memory:).
- Working tree bersih di 28bf2b9.

Kesimpulan untuk asprak/dosen: temuan P3 Armada adalah artefak heuristik fan-in pada model Eloquent inti, bukan utang desain; dibiarkan dan didokumentasikan, bukan dihilangkan paksa.
