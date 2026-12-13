# Panduan Uji Webhook Midtrans Sandbox & Aktivasi Premium di Lokal

Panduan ini menjelaskan langkah menguji alur pembayaran **Midtrans Sandbox → Webhook → Aktivasi Premium** secara lokal pada Windows tanpa transaksi uang nyata.

> [!IMPORTANT]
>
> - Jangan menaruh `MIDTRANS_SERVER_KEY`, `MIDTRANS_CLIENT_KEY`, atau `MIDTRANS_SIGNATURE_SECRET_KEY` di berkas yang di-track Git.
> - Aplikasi secara sengaja menolak mode selain `sandbox` (`MIDTRANS_MODE=sandbox`) dan server key selain awalan `SB-Mid-server-`.
> - Jangan mematikan `MIDTRANS_VERIFY_WITH_STATUS_API=true` di lingkungan bersama/staging. Verifikasi Status API melindungi aplikasi dari notifikasi yang tidak terkonfirmasi.

---

## 1. Prasyarat di Dashboard Midtrans Sandbox

Buka [Midtrans Sandbox Dashboard](https://dashboard.sandbox.midtrans.com/) (pastikan sakelar lingkungan di kiri atas berada pada **Sandbox**):

1. **Aktifkan izin Core API Read (wajib untuk Status API — menghindari HTTP 403)**:
    - Masuk ke **Settings → Access Keys** (atau **Settings → Access Control / API Keys** tergantung versi dashboard Midtrans).
    - Pastikan **Server Key** (`SB-Mid-server-...`) memiliki izin **Core API Read** (status transaksi `/v2/{order_id}/status`).
    - Jika izin sebelumnya belum aktif, aktifkan/perbarui izin lalu salin ulang **Server Key**, **Client Key**, dan **Signature Secret Key** (untuk akun lama, Signature Secret Key bisa bernilai sama dengan Server Key).
2. **Isi variabel `.env` lokal** (jangan commit `.env`):
    ```env
    MIDTRANS_MODE=sandbox
    MIDTRANS_SERVER_KEY=SB-Mid-server-...
    MIDTRANS_CLIENT_KEY=SB-Mid-client-...
    MIDTRANS_SIGNATURE_SECRET_KEY=...
    MIDTRANS_VERIFY_WITH_STATUS_API=true
    MIDTRANS_EXPIRY_HOURS=24
    ```
3. **Verifikasi kesiapan signature lokal** (tanpa mencetak kunci):
    ```powershell
    php artisan midtrans:diagnose-signature
    ```

---

## 2. Jalankan Server Lokal & Tunnel Publik

Webhook Midtrans dikirim dari server Midtrans ke aplikasi Anda, sehingga `localhost` harus diekspos sementara melalui tunnel HTTPS (pilih salah satu):

### Opsi A — Cloudflare Tunnel (`cloudflared`, tanpa akun)

```powershell
# Terminal 1: jalankan Laravel lokal
php artisan serve --host=127.0.0.1 --port=8000

# Terminal 2: buka tunnel HTTPS ke port 8000
cloudflared tunnel --url http://127.0.0.1:8000
```

Salin URL publik yang muncul, misalnya `https://random-subdomain.trycloudflare.com`.

### Opsi B — ngrok

```powershell
# Terminal 1
php artisan serve --host=127.0.0.1 --port=8000

# Terminal 2
ngrok http 8000
```

Salin URL `Forwarding` HTTPS, misalnya `https://xxxx-xx-xx.ngrok-free.app`.

---

## 3. Atur Payment Notification URL di Midtrans Sandbox

1. Di Midtrans Sandbox Dashboard, buka **Settings → Configuration**.
2. Pada kolom **Payment Notification URL**, isi:
    ```text
    https://<host-tunnel-anda>/webhooks/midtrans/notification
    ```
    _(Route ini sengaja berada di luar middleware `auth` dan dikecualikan CSRF pada `bootstrap/app.php`, sementara signature SHA512 diverifikasi ketat oleh `MidtransWebhookController`.)_
3. Pada kolom **Finish Redirect URL** (opsional; transaksi SNAP juga mengirim `callbacks.finish` dari `APP_URL`):
    ```text
    https://<host-tunnel-anda>/billing/payment/callback
    ```
4. Klik **Update** untuk menyimpan konfigurasi.

---

## 4. Uji Alur Pembayaran Sampai Premium Aktif

1. Login sebagai akun EO atau Perusahaan Reguler yang sudah terverifikasi (`verified`, `active`).
2. Buka `/billing`: pastikan banner menampilkan **Mode sandbox** (bukan "Pembayaran belum dikonfigurasi") dan paket saat ini **Reguler**.
3. Pilih paket **Premium** → klik **Lanjutkan Pembayaran** → **Bayar Sekarang**.
4. Di halaman checkout Midtrans Sandbox, pilih metode simulasi (mis. **Virtual Account BCA / GoPay / QRIS**).
5. Selesaikan simulasi pembayaran lewat [Midtrans Payment Simulator](https://simulator.sandbox.midtrans.com/) menggunakan nomor VA / kode dari halaman checkout.
6. Verifikasi hasil di aplikasi (tanpa perlu logout):
    - Buka `/dashboard`: label topbar, badge hero, dan banner bawah langsung berubah dari **Reguler** menjadi **Premium** beserta tanggal berakhir (`+30 hari`).
    - Buka `/billing`: status transaksi menjadi **Lunas**, paket saat ini **Premium · Aktif hingga …**.
    - Buka profil publik akun (`/accounts/{id}` untuk EO atau `/companies/{id}` untuk Perusahaan): badge **Premium** tampil.
    - Uji fitur Premium: EO dapat mengirim **counter offer** dan unggah proposal tanpa batas mingguan; Perusahaan dapat mengirim penawaran dan membuat campaign tanpa batas mingguan.

---

## 5. Penanganan Bila Status API Mengembalikan HTTP 403

- Saat `MIDTRANS_VERIFY_WITH_STATUS_API=true` dan Status API (`/v2/{order_id}/status`) mengembalikan **HTTP 403**:
    - `MidtransWebhookController` mencatat peringatan di `storage/logs/laravel.log` (`Midtrans webhook gagal verifikasi Status API: Midtrans menolak permintaan (HTTP 403)...`) dan membalas **HTTP 503** agar Midtrans menjadwalkan ulang notifikasi.
    - Pembayaran **tetap `pending`** dan **Premium sengaja belum diaktifkan** sampai Status API berhasil mengonfirmasi transaksi.
    - Klik tombol **Periksa status pembayaran** di `/billing` juga akan menampilkan pesan error HTTP 403 yang jelas.
- Perbaiki izin **Core API Read** pada Server Key di dashboard Midtrans Sandbox (Langkah 1), lalu klik **Periksa status pembayaran** pada baris transaksi di `/billing` atau kirim ulang notifikasi dari riwayat transaksi Midtrans Sandbox.
