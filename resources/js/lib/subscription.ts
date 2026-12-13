export type TokenUsage = {
    feature?: string;
    is_premium: boolean;
    limit: number | null;
    used: number;
    remaining: number | null;
    unlimited: boolean;
    resets_at?: string | null;
};

export type SharedPlan = {
    is_premium: boolean;
    label: string;
    ends_at?: string | null;
};

const DAYS_ID = [
    'Minggu',
    'Senin',
    'Selasa',
    'Rabu',
    'Kamis',
    'Jumat',
    'Sabtu',
];

const MONTHS_SHORT_ID = [
    'Jan',
    'Feb',
    'Mar',
    'Apr',
    'Mei',
    'Jun',
    'Jul',
    'Agu',
    'Sep',
    'Okt',
    'Nov',
    'Des',
];

function jakartaParts(iso: string): {
    weekday: string;
    day: number;
    month: string;
    year: number;
    hour: string;
    minute: string;
} | null {
    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return null;
    }

    // Geser ke WIB (UTC+7) secara deterministik agar konsisten lintas browser.
    const wib = new Date(date.getTime() + 7 * 60 * 60 * 1000);

    return {
        weekday: DAYS_ID[wib.getUTCDay()] ?? 'Senin',
        day: wib.getUTCDate(),
        month: MONTHS_SHORT_ID[wib.getUTCMonth()] ?? 'Jan',
        year: wib.getUTCFullYear(),
        hour: String(wib.getUTCHours()).padStart(2, '0'),
        minute: String(wib.getUTCMinutes()).padStart(2, '0'),
    };
}

/**
 * Format tanggal pengisian ulang kuota mingguan, mis:
 * "Senin, 21 Des 2026 pukul 00.00 WIB".
 */
export function formatTokenReset(iso?: string | null): string | null {
    if (!iso) {
        return null;
    }

    const parts = jakartaParts(iso);

    if (!parts) {
        return null;
    }

    return `${parts.weekday}, ${parts.day} ${parts.month} ${parts.year} pukul ${parts.hour}.${parts.minute} WIB`;
}

/**
 * Format tanggal berakhir langganan Premium, mis: "12 Jan 2027".
 */
export function formatPlanEndDate(iso?: string | null): string | null {
    if (!iso) {
        return null;
    }

    const parts = jakartaParts(iso);

    if (!parts) {
        return null;
    }

    return `${parts.day} ${parts.month} ${parts.year}`;
}
