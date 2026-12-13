# Usulan B3 — Retrieval Lintas Kategori

Tanggal: 2026-12-13
Status: **usulan tertulis, belum diimplementasikan**
Prasyarat: B1a/B1b stabil dan B2 sudah diverifikasi di staging.

## Tujuan

Memperluas pool kandidat agar AI dapat menemukan peluang **non-obvious**
yang tidak tertangkap pencocokan kategori persis, tanpa mengubah aturan
wajib yang sudah menjadi gerbang. Retrieval hanya menentukan kandidat mana
yang layak dipertimbangkan; keputusan akhir tetap melewati skor rule-based
dan syarat mutlak.

## Batas tanggung jawab

| Lapisan                        | Tanggung jawab                                                                                                                                 |
| ------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------- |
| Gerbang wajib (rule-based)     | Verifikasi akun, status aktif, profil lengkap, bukan admin, anggaran, lokasi, dan waktu. **Tidak boleh ditawar AI.**                           |
| Retrieval lintas kategori (B3) | Menambah kandidat di luar kategori utama yang masih lolos gerbang wajib.                                                                       |
| AI (Gemini)                    | Hanya relevansi semantik dan peluang non-obvious. Tidak boleh meloloskan kandidat yang gagal gerbang.                                          |
| Peringkat UI (B2)              | `final_score`/`ai_bonus`/`ai_list_position` tetap di balik flag `recommendation_ai.ranking.enabled` (default mati) dengan fallback rule-based. |

## Di mana pool diperluas

1. **Setelah gerbang wajib, sebelum penilaian AI.** Perluasan dilakukan pada
   tahap pengumpulan kandidat di `CompanyMatchingService::ensure()` dan
   `SponsorMatchingService::ensure()`, bukan di dalam `RecommendationScoringService`.
2. **Sumber kandidat tambahan (deterministik, tanpa jaringan):**
    - kategori yang bertetangga dalam taksonomi `config/recommendation.php`
      (mis. `teknologi` ↔ `bisnis`, `musik` ↔ `seni_budaya`);
    - irisan `event_types` campaign dengan kategori proposal;
    - kecocokan audiens/benefit yang sudah tersedia di teks terstruktur,
      bukan tebakan dari nama akun;
    - wilayah yang masih kompatibel menurut hierarki yang ada.
3. **Bukan pengganti pool utama.** Pool utama (kategori persis) tetap
   dihitung lebih dulu dan selalu menjadi mayoritas kandidat.
4. **Baris hasil** tetap disimpan di tabel `matches` dengan `source`
   pembeda (mis. `cross_category`). Tidak perlu kolom baru; skema B1a
   sudah aditif dan cukup.

## Batas kandidat

- Maksimum kandidat tambahan lintas kategori: **12 per arah** (config
  `recommendation_ai.retrieval.max_extra_candidates`, default 12).
- Total kandidat per arah tetap dibatasi `recommendation.limits.max_candidates`
  (saat ini 24). Kandidat tambahan dipotong dengan urutan skor rule-based,
  lalu tie-break stabil.
- Kandidat tambahan diurutkan rule-based sebelum AI; AI hanya menerima
  maksimum `ai_max_candidates_per_run` yang sudah ada.
- Tidak ada ekspansi berulang: satu putaran retrieval per refresh.

## Gerbang wajib yang tetap berlaku

Kandidat lintas kategori **wajib** lolos semua ini sebelum masuk pool:

- akun terverifikasi, aktif, profil lengkap, dan bukan admin;
- anggaran proposal masih beririsan dengan rentang sponsor;
- lokasi kompatibel bila campaign menyebut preferensi wilayah;
- waktu acara masih berada dalam periode campaign;
- proposal published dan belum kedaluwarsa; campaign masih aktif;
- kuota/token AI dan kebijakan data tetap dihormati.

Jika salah satu gagal, kandidat tidak dimasukkan meskipun `ai_relevance`
bernilai 100. Ini harus diuji secara eksplisit.

## Flag dan kebijakan data

- `recommendation_ai.retrieval.enabled` — default **false**; bila mati,
  perilaku sama persis dengan sebelum B3 (tanpa kandidat lintas kategori).
- `GEMINI_DATA_POLICY` tetap `off | dummy_only` (default) `| all_minimal`.
  Nilai tak dikenal = `off`. B3 tidak boleh memaksa `all_minimal`.
- Panggilan Gemini nyata hanya setelah persetujuan eksplisit pengguna.
- Label `"analisis AI, belum diverifikasi"` hanya muncul bila AI benar-benar
  dipakai pada hasil yang ditampilkan.

## Rencana pengujian (belum ditulis)

1. **Flag mati = baseline.** Dengan `retrieval.enabled=false`, daftar
   kandidat dan urutan identik dengan perilaku sebelum B3.
2. **Kandidat lintas kategori masuk hanya bila lolos gerbang.** Pasangan
   beda kategori dengan anggaran/lokasi/waktu valid muncul; pasangan yang
   gagal salah satu syarat tidak pernah muncul.
3. **AI tidak bisa meloloskan gerbang.** `ai_relevance=100` pada kandidat
   yang gagal anggaran/lokasi/waktu tetap dikecualikan.
4. **Batas kandidat.** `max_extra_candidates` dan
   `recommendation.limits.max_candidates` benar-benar memotong hasil, dengan
   tie-break stabil dan refresh idempoten.
5. **Pooling evaluasi.** `recommendations:evaluate` memasukkan kandidat
   lintas kategori ke CSV pooling, menghitung kandidat top-5 tanpa label per
   varian, dan memperingatkan bila NDCG@5 belum lengkap.
6. **Laporan perubahan top-5.** Evaluator melaporkan seberapa sering B3
   mengubah komposisi/urutan top-5 dibanding rule-only, terpisah dari efek
   B2.
7. **Kebijakan data.** `dummy_only` tidak mengirim data nyata; `off` tidak
   memanggil jaringan; seluruh tes memakai `Http::fake()`/
   `Http::preventStrayRequests()`.
8. **UI.** Halaman rekomendasi tetap bebas kata internal dan hanya
   menampilkan label AI saat AI dipakai.

## Rollout

1. Implementasi di balik flag, default mati.
2. Jalankan evaluator pada fixture besar dengan label manusia; bandingkan
   NDCG@5 rule-only vs hybrid vs hybrid+eksplorasi+lintas kategori.
3. Canary staging dengan `GEMINI_DATA_POLICY=dummy_only` dan data contoh.
4. Aktifkan hanya setelah laporan evaluasi dan biaya/kuota model
   terverifikasi dari sumber resmi.
5. Deploy Hostinger tetap ditahan sampai persetujuan terpisah.

## Di luar cakupan

- Tidak ada perubahan `deploy/hostinger/**`, `docs/deploy-hostinger.md`,
  atau `docs/deploy-staging.md`.
- Tidak ada panggilan Gemini nyata, commit, push, atau reset pada tahap ini.
- Tidak ada migrasi baru kecuali ternyata `source` pada `matches` tidak cukup
  menampung penanda retrieval (akan diusulkan terpisah bila diperlukan).
