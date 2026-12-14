import type { InertiaLinkProps } from '@inertiajs/vue3';
import { clsx } from 'clsx';
import type { ClassValue } from 'clsx';
import { twMerge } from 'tailwind-merge';

export function cn(...inputs: ClassValue[]) {
    return twMerge(clsx(inputs));
}

export function toUrl(href: NonNullable<InertiaLinkProps['href']>) {
    return typeof href === 'string' ? href : href?.url;
}

export function formatRupiahInput(
    value: string | number | null | undefined,
): string {
    if (value === null || value === undefined || value === '') return '';
    const digits = String(value).replace(/\D/g, '');
    if (digits === '') return '';
    const number = Number(digits);
    return Number.isFinite(number) ? number.toLocaleString('id-ID') : '';
}

export function rupiahInputDigits(
    value: string | number | null | undefined,
): string {
    if (value === null || value === undefined) return '';
    return String(value).replace(/\D/g, '');
}

export function formatRupiah(value: number | null | undefined): string {
    if (value === null || value === undefined || !Number.isFinite(value)) {
        return '-';
    }

    return `Rp ${value.toLocaleString('id-ID', { maximumFractionDigits: 0 })}`;
}

export function formatRupiahRange(
    min: number | null | undefined,
    max: number | null | undefined,
    options?: {
        emptyText?: string;
        treatZeroAsEmpty?: boolean;
    },
): string {
    const emptyText = options?.emptyText ?? 'Belum ditentukan';
    const hasMin = min !== null && min !== undefined && Number.isFinite(min);
    const hasMax = max !== null && max !== undefined && Number.isFinite(max);

    if (!hasMin && !hasMax) {
        return emptyText;
    }

    if (
        options?.treatZeroAsEmpty &&
        (!hasMin || min === 0) &&
        (!hasMax || max === 0)
    ) {
        return emptyText;
    }

    if (hasMin && hasMax) {
        if (min === max) {
            return formatRupiah(min);
        }

        return `${formatRupiah(min)} – ${formatRupiah(max)}`;
    }

    if (hasMin) {
        return `Mulai ${formatRupiah(min)}`;
    }

    return `Hingga ${formatRupiah(max)}`;
}
