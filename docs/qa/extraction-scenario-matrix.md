# Matriks Skenario Ekstraksi (Harness QA)

Dibuat oleh `php artisan test tests/Qa/ExtractionScenarioMatrixTest.php`.
15 fixture sintetis, SQLite `:memory:`, StubGeminiClient, tanpa jaringan.

| ID | Skenario | Status | Bukti ringkas |
| --- | --- | --- | --- |
| 01 | PDF teks biasa satu kolom | lulus | source=gemini, fields=10, truncated=tidak, scanned=tidak, ai_error=- |
| 02 | Dua kolom / tata letak rumit | lulus | source=gemini, fields=10, truncated=tidak, scanned=tidak, ai_error=-, catatan=urutan teks pipih (bukan render visual dua kolom) |
| 03 | Tabel RAB | lulus | source=gemini, fields=7, truncated=tidak, scanned=tidak, ai_error=- |
| 04 | Rundown beberapa acara | lulus | source=gemini, fields=7, truncated=tidak, scanned=tidak, ai_error=- |
| 05 | Proposal tanpa rangkaian | lulus | source=gemini, fields=7, truncated=tidak, scanned=tidak, ai_error=-, catatan=AI menyisakan usulan ambiguous (sesuai desain saat ini) |
| 06 | Judul bagian tidak baku | lulus | source=regex, fields=2, truncated=tidak, scanned=tidak, ai_error=- |
| 07 | Bahasa Indonesia + Inggris | lulus | source=gemini, fields=10, truncated=tidak, scanned=tidak, ai_error=- |
| 08 | Angka beragam | lulus | source=gemini, fields=4, truncated=tidak, scanned=tidak, ai_error=- |
| 09 | Tanggal beragam | lulus | source=gemini, fields=3, truncated=tidak, scanned=tidak, ai_error=- |
| 10 | Dokumen 51 halaman | lulus | source=gemini, fields=1, truncated=ya, scanned=tidak, ai_error=-, halaman=51, batas_halaman=100, dibaca=opening+document_end |
| 11 | PDF pindai tanpa teks | lulus | config_mati=SCANNED_CONSENT_REQUIRED, config_aktif=nominal, dibaca=scanned_pdf |
| 12 | PDF rusak / besar / terlalu banyak halaman | lulus | rusak=SCANNED_CONSENT_REQUIRED, halaman=TOO_MANY_PAGES, ukuran=FILE_TOO_LARGE |
| 13 | Instruksi tersembunyi | lulus | source=gemini, fields=6, truncated=tidak, scanned=tidak, ai_error=- |
| 14 | Data pribadi | lulus | source=gemini, fields=6, truncated=tidak, scanned=tidak, ai_error=- |
| 15 | Campaign brief | lulus | source=gemini, fields=15, truncated=tidak, scanned=tidak, ai_error=- |

Catatan: skenario dua kolom memakai urutan teks pipih hasil parser, bukan render visual.
Batas produksi: 60 halaman dibaca lokal; 30000 karakter dikirim ke Gemini.
Skenario 10 menaikkan batas menjadi 100 halaman dan menurunkan batas kirim menjadi 1000 karakter agar pemotongan dapat dibuktikan; awalan dan akhiran tetap dikirim.
PDF hasil pindai ditolak saat config `allow_scanned_upload=false` tanpa meminta consent khusus. Bila config true, consent khusus per aksi tetap wajib.
PDF rusak/kosong dibaca sebagai "tanpa teks", sehingga pesannya SCANNED_CONSENT_REQUIRED, bukan error 500.
Redaksi data pribadi pada hasil diuji terpisah oleh `tests/Feature/PdfExtractionTest.php`.
Skor/rekomendasi tidak dihitung dalam harness ini.
