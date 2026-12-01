<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Verifikasi identitas
    |--------------------------------------------------------------------------
    */

    'identity_hash_key' => env('IDENTITY_HASH_KEY', ''),

    'documents' => [
        'disk' => env('VERIFICATION_DOCUMENT_DISK', 'local'),
        'directory' => 'verification-documents',
        'max_files' => (int) env('VERIFICATION_MAX_FILES', 10),
        'max_kb' => (int) env('VERIFICATION_DOCUMENT_MAX_KB', 5120),
        'extensions' => ['pdf', 'jpg', 'jpeg', 'png'],
        'mimetypes' => ['application/pdf', 'image/jpeg', 'image/png'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Matriks verifikasi
    |--------------------------------------------------------------------------
    | - numbers: nomor identitas kanonik (disimpan di identity_numbers).
    | - text_fields: field teks/link yang disimpan di payload submission.
    | - documents: dokumen; required_if mendukung kondisi sederhana.
    |   required_if: { field, equals } atau { field, in: [...] } atau { field, false_or_null: true }
    */
    'matrix' => [
        'eo_individu' => [
            'label' => 'EO Individu',
            'numbers' => ['nik'],
            'text_fields' => [
                'social_portfolio_links' => ['label' => 'Tautan sosial/portofolio', 'required' => true],
            ],
            'documents' => [
                'ktp' => ['label' => 'KTP', 'required' => true],
            ],
        ],
        'eo_organisasi' => [
            'label' => 'EO Organisasi',
            'numbers' => ['nik'],
            'text_fields' => [],
            'documents' => [
                'ktp' => ['label' => 'KTP', 'required' => true],
                'assignment_letter' => ['label' => 'Surat tugas / SK', 'required' => true],
            ],
        ],
        'eo_badan_usaha' => [
            'label' => 'EO Badan Usaha',
            'numbers' => ['nik', 'nib', 'npwp'],
            'text_fields' => [],
            'documents' => [
                'ktp' => ['label' => 'KTP', 'required' => true],
                'nib_document' => ['label' => 'NIB', 'required' => true],
                'npwp_document' => ['label' => 'NPWP', 'required' => true],
                'legalitas' => [
                    'label' => 'Legalitas (PT/CV/Koperasi/Yayasan)',
                    'required' => false,
                    'required_if' => ['field' => 'business_form', 'in' => ['pt', 'cv', 'koperasi', 'yayasan']],
                ],
                'surat_kuasa' => [
                    'label' => 'Surat kuasa',
                    'required' => false,
                    'required_if' => ['field' => 'is_authorized_representative', 'false_or_null' => true],
                ],
            ],
        ],
        'sponsor' => [
            'label' => 'Perusahaan',
            'numbers' => ['nik', 'nib', 'npwp'],
            'text_fields' => [],
            'documents' => [
                'ktp' => ['label' => 'KTP penanggung jawab', 'required' => true],
                'nib_document' => ['label' => 'Dokumen NIB', 'required' => true],
                'npwp_document' => ['label' => 'Dokumen NPWP', 'required' => true],
                'legalitas' => [
                    'label' => 'Akta/legalitas perusahaan',
                    'required' => false,
                    'required_if' => ['field' => 'business_form', 'in' => ['pt', 'cv', 'koperasi', 'yayasan']],
                ],
                'company_document' => ['label' => 'Dokumen Perusahaan Pendukung', 'required' => false],
                'surat_kuasa' => [
                    'label' => 'Surat kuasa',
                    'required' => false,
                    'required_if' => ['field' => 'is_authorized_representative', 'false_or_null' => true],
                ],
            ],
        ],
    ],

    // Pengajuan baru boleh dikirim lagi setelah jeda ini.
    'rejected_wait_days' => (int) env('VERIFICATION_REJECTED_WAIT_DAYS', 7),

    // Setelah batas ini, pengajuan harus ditinjau manual/admin.
    'max_rejections' => (int) env('VERIFICATION_MAX_REJECTIONS', 3),

    // Batas waktu bagi pemilik akun menanggapi permintaan klarifikasi.
    'clarification_days' => (int) env('VERIFICATION_CLARIFICATION_DAYS', 7),

    'retention' => [
        'rejected_documents_days' => (int) env('VERIFICATION_REJECTED_RETENTION_DAYS', 90),
        'banned_documents_days' => (int) env('VERIFICATION_BANNED_RETENTION_DAYS', 365),
    ],

];
