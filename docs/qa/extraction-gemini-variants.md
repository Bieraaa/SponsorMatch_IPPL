# Variasi Respons Gemini (Harness QA)

Dibuat oleh `php artisan test tests/Qa/ExtractionScenarioMatrixTest.php`.
Memakai `StubGeminiClient`; tidak ada request keluar.

| Variasi | Status | Bukti ringkas |
| --- | --- | --- |
| sesuai skema | lulus | source=gemini, fields=1, ai_error=- |
| field hilang | lulus | source=regex, fields=7, ai_error=- |
| tipe salah | lulus | source=regex, fields=7, ai_error=- |
| JSON rusak / kosong | lulus | source=regex, fields=7, ai_error=- |
| nilai tidak ada di sumber | lulus | source=gemini, fields=1, ai_error=- |
| keluaran kosong | lulus | source=regex, fields=7, ai_error=- |
