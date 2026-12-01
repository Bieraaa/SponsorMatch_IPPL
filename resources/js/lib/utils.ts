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
