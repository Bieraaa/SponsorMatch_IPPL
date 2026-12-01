# Audit migrasi penghapusan tabel `post` (Tahap 2b B)

**Status:** laporan saja. Berkas `database/migrations/2026_11_29_000001_drop_post_table.php` **tidak dijalankan, diubah, dipindah, atau dihapus**. Keputusan nasib migrasi ada pada pemilik.

## Isi berkas

| Bagian   | Isi                                                                                                                                                                                                                                                                                                                                                                                                            |
| -------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `up()`   | `Schema::dropIfExists('post')` — menghapus seluruh tabel beserta barisnya bila ada.                                                                                                                                                                                                                                                                                                                            |
| `down()` | Ada. Jika `post` belum ada, membuat ulang struktur: `idPost` (auto increment, primary), `idUser` (unsigned big integer), `description` (text), `imagePath` (string 255, nullable), `deleteAt`, `createdAt`, `updateAt` (timestamp nullable), index `post_user_index` pada `idUser`, dan FK `post.idUser → users.id` dengan `cascadeOnDelete()`. komentar kode menyatakan struktur dikembalikan **tanpa data**. |

## Rujukan skema ke `post`

| Lokasi                                                                                       | Rujukan                                                                                                                                                                             | Penafsiran                                                                                                                               |
| -------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------- |
| `database/migrations/2026_10_21_000003_consolidate_erd_user_into_users.php:67`               | `['post', 'idUser', 'CASCADE']` dalam daftar 18 FK dari tabel anak ke `user.idUser`/`users.id`.                                                                                     | FK **keluar** dari `post` ke `users`. Menghapus tabel `post` tidak melanggar FK ini; penghapusan user tetap tidak terhalang oleh `post`. |
| `database/migrations/2026_11_13_000001_create_company_recommendation_support.php:34,185-205` | `ensurePostTable()` membuat tabel `post` bila belum ada, dengan kolom `idPost`, `idUser`, `description`, `imagePath`, `deleteAt`, `createdAt`, `updateAt`, index `post_user_index`. | Tidak ada FK yang **masuk** ke `post`. Migrasi ini bersifat guarded dan sengaja dibiarkan sesuai keputusan pemilik.                      |
| `database/seeders/DatabaseSeeder.php:43`                                                     | `'post'` masuk daftar tabel yang dikosongkan sebelum seed.                                                                                                                          | Rujukan nama tabel pada seeder; tidak dipanggil dalam pengujian agent dan tidak diubah.                                                  |
| `app/`, `resources/js/`, `routes/`                                                           | Tidak ada model, controller, route, atau komponen aktif yang memakai `post`/`Postingan` (dijaga `tests/Feature/NoDanglingPostReferencesTest.php`).                                  | Penghapusan fitur sudah disengaja dan final.                                                                                             |

Tidak ditemukan tabel lain, kunci asing, atau indeks yang merujuk **`post.idPost`** maupun tabel `post` sebagai parent.

## Efek bila `up()` dijalankan pada database yang masih memuat data

1. Seluruh baris `post` dihapus permanen (`DROP TABLE`), bukan soft delete.
2. Struktur tabel hilang; aplikasi tidak memakainya, sehingga tidak ada kegagalan fungsional langsung di UI/API aktif.
3. FK `post.idUser → users.id` ikut hilang bersama tabel; tidak ada FK lain yang rusak.
4. `down()` hanya mengembalikan struktur kosong. Data lama **tidak bisa dipulihkan** lewat migrasi; pemulihan perlu backup terpisah.
5. Pada MySQL, urutan migrasi matter: migrasi `2026_11_13_..._ensurePostTable()` dapat membuat ulang tabel `post` bila dijalankan setelah drop pada database kosong. Keduanya sengaja tidak dijalankan/diubah agent.
6. Riwayat `migrations` akan mencatat drop bila dijalankan; pada database uji SQLite `:memory:` agent **tidak** menjalankan migrasi ini.

## Rekomendasi untuk pemilik

- Bila database produksi masih memuat data `post` yang ingin disimpan: jalankan backup/`mysqldump` terlebih dahulu atau hapus migrasi drop dari rencana deploy.
- Bila penghapusan memang final: migrasi dapat diterapkan pada salinan, diverifikasi, lalu diputuskan pemilik; agent tidak melakukan langkah ini.
- Nama kolom/typo lama (`desctiption`, `riviews`) dan enum lama sengaja tidak disentuh.
