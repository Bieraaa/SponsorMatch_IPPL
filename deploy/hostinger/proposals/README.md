# Usulan perubahan (BELUM DITERAPKAN)

Folder ini berisi diff usulan dan tes usulan. **Tidak satu pun diterapkan** pada
Fase B. Terapkan hanya setelah Anda menyetujui masing-masing.

| Berkas                       | Tujuan                                                                   | Status |
| ---------------------------- | ------------------------------------------------------------------------ | ------ |
| `01-public-disk-root-env.md` | Disk `public` dengan root dari env (fallback bila symlink tidak mungkin) | Usulan |
| `02-admin-seeder-config.md`  | `AdminSeeder` memakai `config()` agar bisa seed setelah `config:cache`   | Usulan |
| `03-config-platform.md`      | Pin `config.platform.php` ke 8.4.1 sesuai `platform_check.php`           | Usulan |

Aturan: jangan mengubah migrasi lama; jangan menjalankan `migrate:fresh`/
`db:wipe`/`DROP`/`TRUNCATE`; backup sebelum perubahan; jangan mencetak kredensial.
