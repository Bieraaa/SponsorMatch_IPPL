# Checklist Uji Gemini Nyata — Hybrid AI Recommendation (Database Lokal Terpisah)

Panduan ini disusun untuk dijalankan **sendiri oleh pemilik proyek** di mesin lokal (Windows PowerShell 5.1) pada **database MySQL terpisah** — BUKAN pada database utama `SponsorMatch`.

> [!IMPORTANT]
>
> - Jangan menaruh `GEMINI_API_KEY` atau password di berkas yang di-track Git.
> - Jangan mengubah `.env` untuk uji ini; gunakan override variabel lingkungan **hanya di sesi PowerShell aktif**.
> - `AI_RECOMMENDATION_RANKING` tetap `false` selama uji kualitas skor (belum mengaktifkan peringkat B2 di UI).

---

## 1. Cadangkan Database Utama (`SponsorMatch`)

Jalankan `mysqldump` sebelum melakukan percobaan apa pun agar salinan pemulihan tersedia. Ganti `<user_mysql>` sesuai akun MySQL lokal Anda (password akan diminta secara interaktif agar tidak tercatat di riwayat shell).

> [!NOTE]
> Jika `mysqldump` atau `mysql` belum masuk `PATH` Windows, ganti perintah `mysqldump` dengan `& "C:\Program Files\MySQL\MySQL Server 8.0\bin\mysqldump.exe"` dan `mysql` dengan `& "C:\Program Files\MySQL\MySQL Server 8.0\bin\mysql.exe"`.

```powershell
New-Item -ItemType Directory -Force -Path D:\SponsorMatch\storage\app\backups | Out-Null
$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
mysqldump -h 127.0.0.1 -P 3306 -u <user_mysql> -p --single-transaction --routines --triggers SponsorMatch > "D:\SponsorMatch\storage\app\backups\SponsorMatch-$stamp.sql"
```

Pastikan ukuran berkas hasil backup lebih dari 0 byte sebelum lanjut:

```powershell
Get-Item "D:\SponsorMatch\storage\app\backups\SponsorMatch-$stamp.sql" | Select-Object Name, Length
```

---

## 2. Pengaman & Buat Database Uji Terpisah

### 2.1 Pastikan tidak ada cache config

Jika `bootstrap/cache/config.php` ada, override variabel lingkungan sesi akan diabaikan dan perintah bisa mengenai database utama.

```powershell
Set-Location D:\SponsorMatch
Test-Path bootstrap/cache/config.php
```

Hasil **wajib `False`**. Jika `True`, jangan lanjut sebelum Anda membersihkan cache config secara sadar.

### 2.2 Buat database uji kosong (`sponsormatch_gemini_uji`)

```powershell
mysql -h 127.0.0.1 -P 3306 -u <user_mysql> -p -e "CREATE DATABASE IF NOT EXISTS sponsormatch_gemini_uji CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; SHOW TABLES FROM sponsormatch_gemini_uji;"
```

Pastikan `SHOW TABLES` kosong (0 tabel).

---

## 3. Set Override Sesi PowerShell (Tanpa Mengubah `.env`)

Jika `GEMINI_API_KEY` **belum** terisi di `.env` lokal, masukkan kunci secara tersembunyi melalui `Read-Host -AsSecureString` (tidak muncul di layar dan tidak ditulis ke berkas mana pun). Jika `GEMINI_API_KEY` sudah terisi di `.env`, blok `Read-Host` di bawah boleh dilewati agar Laravel membaca kunci langsung dari `.env`:

```powershell
# Opsional: jalankan hanya bila GEMINI_API_KEY belum terisi di .env lokal
$secureKey = Read-Host -Prompt "Masukkan GEMINI_API_KEY" -AsSecureString
$bstr = [System.Runtime.InteropServices.Marshal]::SecureStringToBSTR($secureKey)
try {
    $env:GEMINI_API_KEY = [System.Runtime.InteropServices.Marshal]::PtrToStringAuto($bstr)
} finally {
    [System.Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr)
}

$env:DB_DATABASE = 'sponsormatch_gemini_uji'
$env:GEMINI_ENABLED = 'true'
$env:AI_RECOMMENDATION_ENABLED = 'true'
$env:GEMINI_DATA_POLICY = 'dummy_only'
$env:AI_RECOMMENDATION_RANKING = 'false'
$env:ALLOW_DEMO_SEED = 'true'
$env:DEMO_USER_PASSWORD = [Guid]::NewGuid().ToString('N') + 'Aa1!'
```

**Verifikasi target database dan model aktif sebelum setiap perintah tulis:**

```powershell
php artisan config:show database.connections.mysql.database
php artisan config:show recommendation_ai.model
```

Output target database **wajib** menampilkan `sponsormatch_gemini_uji`. Jika bukan, **BERHENTI**. _(Perhatikan `recommendation_ai.model` mengikuti `GEMINI_RECOMMENDATION_MODEL`, atau fallback ke `GEMINI_MODEL` di `.env`, lalu `gemini-3.8-flash`.)_

---

## 4. Migrasi, Seeder, dan Siapkan Baris `matches`

```powershell
php artisan config:show database.connections.mysql.database
php artisan migrate

php artisan config:show database.connections.mysql.database
php artisan db:seed

php artisan config:show database.connections.mysql.database
php artisan recommendations:recompute
```

_(Catatan: `recommendations:recompute` hanya menghitung ulang 3 baris `matches` bawaan seeder pada arah `eo_to_company`. Untuk mengisi seluruh pasangan rule-based pada kedua arah — 7 baris beragam — tanpa panggilan Gemini sebelum menjalankan `--limit=1` dan `--limit=6`, jalankan perintah rule-based berikut:)_

```powershell
php artisan config:show database.connections.mysql.database
php artisan tinker --execute="App\Models\Proposal::where('data_origin','dummy')->where('status','published')->each(fn(\$p)=>app(App\Services\SponsorMatchingService::class)->ensure(\$p,true)); App\Models\User::where('role','sponsor')->where('data_origin','dummy')->each(fn(\$u)=>app(App\Services\CompanyMatchingService::class)->ensure(\$u,true)); echo App\Models\SponsorMatch::count();"
```

---

## 5. Pra-Cek Payload (`--dry-run --show-payload --limit=1`)

Jalankan pratinjau tanpa menulis ke database dan tanpa memanggil Gemini:

```powershell
php artisan config:show database.connections.mysql.database
php artisan recommendations:precompute-ai --dry-run --show-payload --limit=1
```

Periksa output secara visual:

- `Policy data`: `dummy_only`
- `Fitur AI aktif`: `ya`
- Pastikan payload JSON & prompt **tidak mengandung** email, nomor telepon, NPWP, NIB, nama kontak personal (`users.name`), maupun path/query website.

---

## 6. Uji Panggilan Gemini Nyata Bertahap (`--limit=1`, lalu `--limit=6`)

### 6.1 Panggilan pertama (`--limit=1`)

```powershell
php artisan config:show database.connections.mysql.database
php artisan recommendations:precompute-ai --limit=1
```

Verifikasi langsung 1 baris yang baru terisi (pastikan `ai_model` adalah nama model Gemini nyata, **bukan** `stub`):

```powershell
mysql -h 127.0.0.1 -P 3306 -u <user_mysql> -p sponsormatch_gemini_uji -e "
SELECT idMatches, direction, score, ai_status, ai_model, ai_relevance, ai_confidence, ai_bonus, ai_final_score, ai_error, CHAR_LENGTH(ai_reason) AS reason_len
FROM matches
WHERE ai_generated_at IS NOT NULL
ORDER BY ai_generated_at DESC
LIMIT 5;
"
```

Pastikan:

- `ai_status = 'ok'`
- `ai_model` bukan `'stub'` (sesuai model Gemini aktif di `.env`, mis. `gemini-flash-latest` atau `gemini-3.8-flash`)
- `ai_error` bernilai `NULL`
- `ai_final_score` = `clamp(0, 100, score + ai_bonus)`

_(Jika `ai_status = 'error'` dengan `ai_error = 'UNEXPECTED'`, periksa baris terakhir `storage/logs/laravel.log` sebelum lanjut ke `--limit=6`.)_

### 6.2 Batch lanjutan (`--limit=6`)

Bila langkah `--limit=1` bersih (tidak `AUTH`, `MODEL_NOT_FOUND`, `QUOTA`, atau `INVALID_RESPONSE`), lanjutkan:

```powershell
php artisan config:show database.connections.mysql.database
php artisan recommendations:precompute-ai --limit=6
```

_(Catatan: bila sebelumnya pernah menjalankan `--stub`, precompute nyata otomatis menimpa baris `ai_model='stub'` tanpa perlu `--force`.)_

---

## 7. Query SQL Analisis Sebaran `ai_relevance`

Jalankan query berikut pada `sponsormatch_gemini_uji` (mengecualikan baris `ai_model = 'stub'`):

### 7.1 Ringkasan statistik (`min`, `max`, `rata-rata`, `simpangan baku`, dan konsentrasi `80–90`)

```sql
SELECT
    COUNT(*) AS total_valid,
    MIN(ai_relevance) AS min_relevance,
    MAX(ai_relevance) AS max_relevance,
    ROUND(AVG(ai_relevance), 2) AS avg_relevance,
    ROUND(STDDEV_SAMP(ai_relevance), 2) AS stddev_samp,
    ROUND(STDDEV_POP(ai_relevance), 2) AS stddev_pop,
    SUM(CASE WHEN ai_relevance BETWEEN 80 AND 90 THEN 1 ELSE 0 END) AS count_80_90,
    ROUND(
        100.0 * SUM(CASE WHEN ai_relevance BETWEEN 80 AND 90 THEN 1 ELSE 0 END) / NULLIF(COUNT(*), 0),
        2
    ) AS pct_80_90
FROM matches
WHERE ai_status = 'ok'
  AND ai_model IS NOT NULL
  AND ai_model <> 'stub'
  AND ai_relevance IS NOT NULL;
```

### 7.2 Histogram per rentang 10 poin (`0–9`, `10–19`, ..., `90–100`)

```sql
SELECT
    CASE
        WHEN ai_relevance >= 90 THEN '90-100'
        ELSE CONCAT(FLOOR(ai_relevance / 10) * 10, '-', FLOOR(ai_relevance / 10) * 10 + 9)
    END AS bucket_relevance,
    COUNT(*) AS jumlah_baris
FROM matches
WHERE ai_status = 'ok'
  AND ai_model IS NOT NULL
  AND ai_model <> 'stub'
  AND ai_relevance IS NOT NULL
GROUP BY bucket_relevance
ORDER BY MIN(ai_relevance);
```

### 7.3 Ambil 3 contoh `ai_reason` (dan `ai_opportunities`) untuk peninjauan kualitas

```sql
SELECT
    idMatches,
    score AS rule_score,
    ai_relevance,
    ai_confidence,
    ai_bonus,
    ai_final_score,
    ai_model,
    ai_reason,
    ai_opportunities
FROM matches
WHERE ai_status = 'ok'
  AND ai_model IS NOT NULL
  AND ai_model <> 'stub'
ORDER BY ai_relevance DESC, idMatches ASC
LIMIT 3;
```

---

## 8. Kriteria "Skor Tidak Membedakan"

Anggap kualitas penilaian **belum membedakan kandidat** bila salah satu terjadi pada sampel yang beragam (campuran pasangan cocok, sedang, dan lintas kategori):

1. **`pct_80_90 >= 80%`**: minimal 80% nilai `ai_relevance` menumpuk di rentang sempit `80–90`.
2. **Rentang atau sebaran terlalu sempit**: `(max_relevance - min_relevance) <= 10` atau `stddev_pop < 5` pada minimal 6 pasangan berbeda.
3. **Alasan generik/berulang**: mayoritas `ai_reason` memakai kalimat yang hampir identik tanpa merujuk detail bisnis proposal/campaign.

**Tindakan bila kriteria ini terpicu**:

- **Jangan** menyalakan `AI_RECOMMENDATION_RANKING=true` (B2).
- Catat temuan dan diskusikan kalibrasi prompt (`AI_RECOMMENDATION_PROMPT_VERSION`) bersama reviewer sebelum lanjut ke B2.

---

## 8b. Profil Free Tier (Batas Harian Gemini)

Pada proyek Google AI Studio tingkat gratis (_Free Tier_), `gemini-3.8-flash` teramati memiliki batas **20 request per hari** (`generate_content_free_tier_requests`). Untuk mencegah habisnya kuota dalam satu kali eksekusi batch:

```powershell
$env:GEMINI_RECOMMENDATION_TIMEOUT = '35'
$env:AI_RECOMMENDATION_THINKING_LEVEL = 'low'
$env:AI_RECOMMENDATION_BATCH = '5'
$env:AI_RECOMMENDATION_SCHEDULE_MINUTES = '30'
$env:AI_RECOMMENDATION_GLOBAL_DAILY = '18'
```

Hal penting yang perlu diperhatikan pada Profil Free Tier:

- **Batas aman jadwal**: dengan `SCHEDULE_MINUTES=30` (`1.800` detik) dan `TIMEOUT=35` detik, batas aman adalah `floor(1800 * 0.8 / 35) = 41` baris/batch (`BATCH=5` jauh di bawah batas aman).
- **Timeout ikut dihitung kuota**: request yang gagal `TIMEOUT` (`cURL error 28`) di sisi klien tetap bisa diterima dan dihitung oleh server Google terhadap kuota harian.
- **Reset harian**: kuota Free Tier direset harian; waktu reset pastinya (zona waktu/jam persis) **perlu verifikasi langsung di dashboard Google AI Studio** (`https://ai.dev/rate-limit`).
- **Rem lokal harian**: `AI_RECOMMENDATION_GLOBAL_DAILY=18` menahan panggilan dari sisi aplikasi sebelum menyentuh batas keras 20/hari di Google, dan _circuit-breaker_ batch akan langsung menghentikan loop bila Google tetap mengembalikan `429 QUOTA` atau `403 AUTH`.

---

## 9. Yang Harus Dikirim Balik ke Reviewer

Kirim ringkasan berikut (tanpa API key, tanpa isi `.env`, dan tanpa data pribadi apa pun):

1. **Nama model aktual** (`ai_model`) dan jumlah baris berhasil (`ai_status='ok'`) vs gagal (`ai_status='error'` + kode `ai_error` bila ada).
2. **Angka sebaran `ai_relevance`**: `total_valid`, `min`, `max`, `avg`, `stddev_samp`/`stddev_pop`, `pct_80_90`, dan tabel histogram per 10.
3. **3 contoh `ai_reason`** (beserta `rule_score`, `ai_relevance`, `ai_confidence`, `ai_bonus`, `ai_final_score`) — periksa ulang sebelum mengirim bahwa tidak ada email, nomor telepon, nama pribadi, NIB, atau NPWP.

---

## 10. Pembersihan Setelah Uji (Opsional)

Bersihkan variabel sesi dan hapus database uji hanya setelah Anda selesai mencatat hasil:

```powershell
Remove-Item Env:GEMINI_API_KEY, Env:DB_DATABASE, Env:DEMO_USER_PASSWORD -ErrorAction SilentlyContinue
```

Database uji (`sponsormatch_gemini_uji`, maupun DB uji C1 sebelumnya) dapat dihapus sendiri oleh pengguna kapan pun lewat perintah `DROP DATABASE` di klien MySQL lokal jika sudah tidak diperlukan.
