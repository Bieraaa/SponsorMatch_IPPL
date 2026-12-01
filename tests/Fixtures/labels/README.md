# Label relevansi (opsional)

Taruh berkas `.csv` di direktori ini bila pemilik-data sudah menyediakan label
relevansi nyata. Format tiap baris:

```csv
proposal, perusahaan, cocok|tidak|ragu
```

Kolom `proposal` adalah judul proposal, `perusahaan` adalah nama perusahaan,
dan label terakhir salah satu dari `cocok`, `tidak`, atau `ragu`. Baris dengan
label `ragu` tidak dihitung sebagai hit. Tanpa berkas `.csv` di sini, perintah
`php artisan recommendations:evaluate` menampilkan `label belum tersedia`
untuk precision@3 dan precision@5.
