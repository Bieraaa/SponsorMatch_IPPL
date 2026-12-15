/** Hasil ekstraksi satu field (bentuk kanonik dari backend). */
export type ExtractionFieldResult = {
    value: string | number | boolean | null | Array<Record<string, unknown>>;
    status: 'found' | 'not_found' | 'ambiguous';
    confidence: 'tinggi' | 'sedang' | 'rendah';
    source: {
        page: number | null;
        snippet: string;
    };
};

/** Bagian dokumen yang dibaca/dilewati saat menyiapkan prompt. */
export type ExtractionSectionKey =
    | 'opening'
    | 'rundown'
    | 'rab'
    | 'sponsorship_packages'
    | 'participant_target'
    | 'document_end'
    | 'scanned_pdf';

/** Kode kegagalan ekstraksi yang dipakai UI untuk pesan spesifik. */
export type ExtractionErrorCode =
    | 'AI_UNAVAILABLE'
    | 'EMPTY_TEXT'
    | 'SCANNED_CONSENT_REQUIRED'
    | 'RATE_LIMIT_USER'
    | 'RATE_LIMIT_GLOBAL'
    | 'FILE_TOO_LARGE'
    | 'TOO_MANY_PAGES'
    | 'WAKTU_TIDAK_CUKUP'
    | 'TIMEOUT'
    | 'NO_FIELDS_FOUND'
    | 'EXTRACTION_FAILED'
    | 'SESSION_EXPIRED'
    | 'NETWORK_ERROR';

/** Respons gagal endpoint ekstraksi dokumen. */
export type ExtractionErrorResponse = {
    code?: ExtractionErrorCode;
    message: string;
    allow_scanned_upload?: boolean;
    read_sections?: ExtractionSectionKey[];
    skipped_sections?: ExtractionSectionKey[];
};

/** Respons endpoint ekstraksi dokumen. */
export type ExtractionResponse = {
    fields: Record<
        string,
        string | number | null | Array<Record<string, unknown>>
    >;
    field_results: Record<string, ExtractionFieldResult>;
    filled: string[];
    textLength: number;
    text_limit?: number;
    send_text_limit?: number;
    send_text_length?: number;
    truncated?: boolean;
    source?: 'gemini' | 'regex';
    scanned: boolean;
    ai_error?: string | null;
    prompt_version?: string;
    warnings: string[];
    unmapped: string[];
    read_sections?: ExtractionSectionKey[];
    skipped_sections?: ExtractionSectionKey[];
};

/** Label tampilan untuk field kanonik yang dikirim backend. */
export const EXTRACTION_FIELD_LABELS: Record<string, string> = {
    title: 'Judul',
    category: 'Kategori',
    description: 'Deskripsi',
    purpose: 'Tujuan',
    target_audience: 'Audiens',
    participant_estimate: 'Perkiraan peserta',
    location: 'Lokasi',
    start_date: 'Tanggal mulai',
    end_date: 'Tanggal selesai',
    budget_min: 'Anggaran minimum',
    budget_max: 'Anggaran maksimum',
    need_type: 'Jenis kebutuhan',
    sponsorship_packages: 'Paket sponsorship',
    benefits: 'Benefit sponsor',
    events: 'Rangkaian acara',
    target_location: 'Lokasi target',
    total_budget: 'Total anggaran',
    objectives: 'Tujuan campaign',
    event_categories: 'Kategori acara',
    regions: 'Wilayah',
    event_types: 'Jenis acara',
    support_type: 'Jenis dukungan',
    desired_benefits: 'Benefit yang diinginkan',
    exclusions: 'Pengecualian',
    period_start: 'Periode mulai',
    period_end: 'Periode selesai',
    estimated_participant: 'Estimasi peserta',
};

/** Label ringkas untuk bagian dokumen pada peninjauan. */
export const EXTRACTION_SECTION_LABELS: Record<ExtractionSectionKey, string> = {
    opening: 'Awalan dokumen',
    rundown: 'Rangkaian acara',
    rab: 'Rencana anggaran',
    sponsorship_packages: 'Paket sponsorship',
    participant_target: 'Target peserta',
    document_end: 'Akhir dokumen',
    scanned_pdf: 'Berkas hasil pindai',
};

/**
 * Panduan tambahan bila server hanya mengirim kode tanpa pesan. Pesan dari
 * server tetap dipakai karena sudah disesuaikan dengan konfigurasi aplikasi.
 */
export const EXTRACTION_ERROR_GUIDANCE: Record<ExtractionErrorCode, string> = {
    AI_UNAVAILABLE: 'Layanan ekstraksi tidak tersedia. Isi form secara manual.',
    EMPTY_TEXT:
        'PDF tidak memuat teks yang bisa dibaca. Isi form secara manual.',
    SCANNED_CONSENT_REQUIRED:
        'PDF hasil pindai belum diizinkan untuk dikirim. Isi form secara manual.',
    RATE_LIMIT_USER:
        'Batas ekstraksi per jam tercapai. Isi manual atau coba lagi nanti.',
    RATE_LIMIT_GLOBAL:
        'Kuota ekstraksi harian habis. Isi manual atau coba lagi besok.',
    FILE_TOO_LARGE:
        'Ukuran dokumen melebihi batas ekstraksi. Isi form secara manual.',
    TOO_MANY_PAGES:
        'Jumlah halaman melebihi batas ekstraksi. Isi form secara manual.',
    WAKTU_TIDAK_CUKUP:
        'Waktu proses tidak cukup untuk ekstraksi dokumen ini. Unggah PDF berbasis teks atau isi form secara manual.',
    TIMEOUT:
        'Koneksi ke layanan ekstraksi melebihi batas waktu. Unggah PDF berbasis teks atau isi form secara manual.',
    NO_FIELDS_FOUND:
        'Tidak ada isian yang dikenali dari PDF ini. Isi form secara manual.',
    EXTRACTION_FAILED:
        'Dokumen PDF tidak bisa dibaca. Periksa berkas lalu isi manual.',
    SESSION_EXPIRED:
        'Sesi kamu sudah berakhir. Muat ulang halaman lalu coba lagi.',
    NETWORK_ERROR:
        'Tidak bisa menghubungi server. Periksa koneksi lalu isi manual.',
};
