# Usulan 03 — Pin `config.platform.php` ke 8.4.1

**Status: BELUM DITERAPKAN. Hanya usulan.**

## Bukti

`vendor/composer/platform_check.php` (hasil `composer install --no-dev`) berisi:

```php
if (!(PHP_VERSION_ID >= 80401)) {
    $issues[] = 'Your Composer dependencies require a PHP version ">= 8.4.1"...';
}
```

Paket di `composer.lock` yang mensyaratkan `php >= 8.4.1`:
`symfony/clock`, `symfony/console`, `symfony/css-selector`, `symfony/error-handler`,
`symfony/event-dispatcher`, `symfony/finder`, `symfony/http-foundation`,
`symfony/http-kernel`, `symfony/mailer`, `symfony/mime`, `symfony/process`,
`symfony/property-access`, `symfony/property-info`, `symfony/routing`,
`symfony/serializer`, `symfony/string`, `symfony/translation`, `symfony/type-info`,
`symfony/uid`, `symfony/var-dumper`.

Artinya `composer.json` `"php": "^8.3"` **tidak cukup**; runtime harus >= 8.4.1.

## Diff usulan (target 8.4.1 — disarankan)

```diff
--- a/composer.json
+++ b/composer.json
@@
     "config": {
         "optimize-autoloader": true,
         "preferred-install": "dist",
         "sort-packages": true,
+        "platform": {
+            "php": "8.4.1"
+        },
         "allow-plugins": {
```

Setelah mengubah `composer.json`, segarkan hash lock tanpa mengubah versi paket:

```bash
composer update --lock
```

Periksa `git diff composer.lock`; seharusnya hanya `content-hash` (dan
`platform` bila tercatat), bukan versi paket. Jika versi berubah, batalkan dan
review ulang.

## Bila Anda tetap harus PHP 8.3

Itu **tidak** bisa dicapai hanya dengan `config.platform`. Anda harus:

```bash
composer config platform.php 8.3.0
composer update
```

Ini akan **menurunkan** Symfony/Laravel ke versi yang mendukung 8.3, mengubah
`composer.lock` secara besar, dan berisiko. Tidak disarankan tanpa review
menyeluruh dan uji ulang. Keputusan ada pada Anda.

## Catatan

- `config.platform` hanya memengaruhi resolusi dependensi; ia tidak membuat kode
  Symfony 8.1 berjalan di PHP 8.3.
- Skrip `deploy/hostinger/build-package.ps1` membaca `platform_check.php` dan
  menolak ZIP bila target PHP lebih rendah dari syarat vendor.
