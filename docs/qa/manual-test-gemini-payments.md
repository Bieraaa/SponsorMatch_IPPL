# Panduan Uji Manual: Gemini (Ekstraksi PDF & Rekomendasi) dan Midtrans Sandbox

Dokumen ini disiapkan untuk **pengujian manual oleh pengguna** pada lingkungan lokal/staging terpisah. Jangan pernah menuliskan, menyalin, atau mencetak nilai kunci API, Server Key, atau Signature Secret Key ke log atau berkas yang di-track git.

---

## Prasyarat Umum

1. Pastikan `bootstrap/cache/config.php` **tidak ada** bila ingin memakai override variabel lingkungan per sesi PowerShell.
2. Pastikan database uji terpisah (bukan database utama `SponsorMatch`) sudah termigrasi penuh jika melakukan uji tulis atau precompute AI.
3. Periksa konfigurasi `.env` (cukup pastikan terisi, jangan mencetak nilainya):
    - Gemini: `GEMINI_ENABLED=true`, `GEMINI_API_KEY` terisi, `GEMINI_MODEL` / `AI_RECOMMENDATION_MODEL` sesuai model aktif, `GEMINI_VERIFY_SSL=true` (untuk lokal Windows, pastikan `curl.cainfo` / `openssl.cafile` di `php.ini` mengarah ke `cacert.pem`).
    - Midtrans Sandbox: `MIDTRANS_MODE=sandbox`, `MIDTRANS_SERVER_KEY` berawalan `SB-Mid-server-`, `MIDTRANS_CLIENT_KEY` berawalan `SB-Mid-client-`, `MIDTRANS_SIGNATURE_SECRET_KEY` terisi.

---

## 1. Uji Manual Ekstraksi PDF (EO & Perusahaan)

> [!IMPORTANT]
> **Catatan Kebijakan Data Ekstraksi PDF**: Ekstraksi dokumen PDF mengirim isi teks PDF (atau file pindaian bila consent khusus dicentang) ke Google Gemini **terlepas dari nilai `GEMINI_DATA_POLICY`**, selama pengguna mencentang persetujuan eksplisit di form dan `GEMINI_ENABLED=true`. `GEMINI_DATA_POLICY` hanya mengatur jalur **rekomendasi AI** (`recommendations:precompute-ai`). Karena itu, gunakan dokumen PDF yang tidak berisi data pribadi sensitif saat menguji pada tingkat gratis Gemini.

### Langkah EO (Tambah Proposal)

1. Login sebagai akun EO yang terverifikasi, buka `/proposals`, klik **+ Tambah Proposal**.
2. Unggah PDF proposal berbasis teks (ukuran di bawah batas `EXTRACTION_MAX_FILE_KB`), centang persetujuan ekstraksi AI, lalu klik **Ekstrak dari PDF**.
3. **Hasil yang diharapkan**:
    - Field judul, kategori, deskripsi, audiens, anggaran, tanggal, dan benefit terisi otomatis.
    - Panel tinjauan ekstraksi menampilkan ringkasan field terbaca tanpa menyimpan proposal ke database sebelum tombol **Simpan Proposal** ditekan.
    - Cek ukuran popup dan textarea: deskripsi dan benefit tampil lega dan penuh selebar popup tanpa scroll horizontal.
4. Uji jalur gagal aman: unggah PDF saat `GEMINI_ENABLED=false` (di sesi terpisah) -> sistem jatuh balik ke parser lokal atau menampilkan pesan ramah tanpa error 500.

### Langkah Perusahaan (Buat Campaign)

1. Login sebagai akun Perusahaan yang terverifikasi, buka `/company/campaigns`, klik **Buat Campaign**.
2. Pastikan **tidak ada** dropdown `Status` di bagian Preferensi & Dukungan.
3. Unggah PDF brief campaign, centang persetujuan ekstraksi, klik **Ekstrak dari PDF**.
4. Simpan form -> **Hasil yang diharapkan**:
    - Toast menyatakan campaign berhasil disimpan sebagai **draft** dan dapat diaktifkan dari kartu campaign.
    - Saat diaktifkan dari kartu lalu diedit isiannya tanpa mengubah status, status campaign tetap `active`.

---

## 2. Uji Manual Rekomendasi AI (`recommendations:precompute-ai`)

> [!NOTE]
> **Penting tentang `data_origin` akun baru**:
> Semua akun, proposal, dan campaign yang dibuat melalui registrasi/UI memiliki `data_origin = 'real'`.
> Saat `GEMINI_DATA_POLICY=dummy_only` (default), pasangan dengan `data_origin='real'` **dilewati** dan tidak dikirim ke Gemini — hanya data contoh (`data_origin='dummy'`) yang diproses.
> Mengubah `GEMINI_DATA_POLICY=all_minimal` adalah **keputusan eksplisit pengguna** (hanya kirim field bisnis ter-whitelist tanpa PII, dan perhatikan syarat privasi tingkat gratis vs berbayar Google AI Studio).

### Urutan Perintah Aman (PowerShell, DB Uji Terpisah)

1. Buktikan target DB terlebih dahulu:
    ```powershell
    php artisan config:show database.connections.mysql.database
    ```
2. **Dry-run + inspeksi payload (0 panggilan jaringan)**:
    ```powershell
    php artisan recommendations:precompute-ai --dry-run --show-payload --limit=1
    ```
    Periksa output JSON payload: pastikan **0 PII** (tidak ada email, telepon, NPWP, NIB, nama kontak, atau path URL website).
3. **Uji 1 panggilan nyata**:
    ```powershell
    php artisan recommendations:precompute-ai --limit=1 --force
    ```
    Verifikasi di tabel `matches` DB uji:
    - `ai_status = 'ok'`
    - `ai_model` berisi versi model aktual dari respons Gemini (bukan `'stub'`)
    - `ai_relevance` (0–100), `ai_confidence` (0–1), `ai_reason` tidak terpotong di tengah kata dan tidak mengandung kata terlarang UI (`demo`, `dummy`, `contoh`, `seed`, `test`, `data uji`).
4. **Uji batch kecil (`--limit=6`)**:
    ```powershell
    php artisan recommendations:precompute-ai --limit=6
    ```
    Periksa sebaran `ai_relevance` (min, max, rata-rata) agar skor benar-benar membedakan kandidat (bukan mengelompok di 80–90 semua).
5. **Uji ranking flag (opsional)**:
    - Saat `AI_RECOMMENDATION_RANKING=false`, halaman rekomendasi tetap memakai urutan rule-based dan **tidak** menampilkan label AI.
    - Saat `AI_RECOMMENDATION_RANKING=true`, hanya hasil dengan `ai_model != 'stub'` yang memengaruhi skor akhir/eksplorasi dan menampilkan label `"analisis AI, belum diverifikasi"`.

---

## 3. Uji Manual Pembayaran Midtrans Sandbox & Badge Navbar Otomatis

### Tugas Persiapan Pengguna (di luar kode)

1. **Aktifkan izin Core API Read (Status API)** di Midtrans Sandbox Dashboard (atau hubungi dukungan Midtrans bila akun sandbox mengembalikan HTTP 403 pada endpoint `GET /v2/{order_id}/status`). Selama izin ini belum aktif, webhook yang memakai verifikasi Status API akan mengembalikan status **"Menunggu verifikasi pembayaran"** dan Premium **tidak** aktif (fail-closed yang aman).
2. **Jalankan tunnel lokal** agar webhook Midtrans bisa mencapai server lokal:
    - Contoh dengan `cloudflared` atau `ngrok` mengarah ke port `php artisan serve` (mis. `http://127.0.0.1:8000`).
3. **Atur Payment Notification URL** di Midtrans Sandbox Dashboard -> _Settings -> Configuration_ ke:
   `https://<domain-tunnel-anda>/webhooks/midtrans/notification`
4. **Pastikan `MIDTRANS_SIGNATURE_SECRET_KEY`** di `.env` sesuai dengan _Signature Secret Key_ pada dashboard Midtrans (untuk akun lama nilainya dapat sama dengan Server Key).

### Langkah Uji End-to-End di Browser

1. Login sebagai akun EO atau Perusahaan berstatus **Reguler**. Perhatikan badge di navbar kanan atas bertuliskan **Reguler**.
2. Buka `/billing`, klik **Lanjutkan Pembayaran** untuk paket Premium sesuai peran.
3. Selesaikan pembayaran simulasi di halaman Snap Sandbox (mis. Virtual Account / GoPay Simulator Midtrans).
4. Setelah diarahkan kembali ke `/billing`:
    - Halaman secara otomatis melakukan polling ringan ke `GET /billing/payments/{id}/status` (maks 12 kali, interval 3 detik, memprioritaskan status DB dari webhook).
    - **Hasil yang diharapkan saat webhook + Status API sukses**:
        - Toast sukses muncul.
        - Status tagihan berubah menjadi **Lunas**.
        - Badge di navbar **langsung berubah dari `Reguler` menjadi `Premium`** tanpa reload manual.
        - Membuka `/dashboard` langsung menampilkan paket **Premium** + tanggal berakhir, kuota mingguan menjadi tanpa batas, dan fitur Premium (mis. counter offer untuk EO) langsung terbuka.
    - **Hasil yang diharapkan bila Status API mengembalikan 403**:
        - Polling langsung berhenti (tidak membanjiri API).
        - UI menampilkan pesan ramah (tanpa kode teknis `HTTP 403` atau pesan mentah Midtrans), status tagihan **"Menunggu verifikasi pembayaran"**, tombol **Cek status**, dan akun tetap **Reguler** (tidak ada aktivasi diam-diam dari URL).

---

## 4. Diagnostik Signature Webhook Midtrans

Jika webhook dari Midtrans Sandbox ditolak dengan HTTP 403 (_signature mismatch_), jalankan perintah diagnostik berikut (perintah ini **tidak** mencetak kunci rahasia):

```powershell
php artisan midtrans:diagnose-signature --order-id="<ORDER_ID>" --status-code="200" --gross-amount="99000.00" --signature="<SIGNATURE_DARI_LOG_MIDTRANS>"
```

- Periksa apakah kecocokan hash menunjukkan `signature_secret_key` atau `server_key`, lalu sesuaikan `MIDTRANS_SIGNATURE_SECRET_KEY` di `.env` lokal Anda tanpa melakukan commit berkas `.env`.
