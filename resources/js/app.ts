import { createInertiaApp } from '@inertiajs/vue3';
import { initializeTheme } from '@/composables/useAppearance';
import AdminLayout from '@/layouts/AdminLayout.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { initializeFlashToast } from '@/lib/flashToast';

const envAppName = import.meta.env.VITE_APP_NAME?.trim();
const appName =
    envAppName && envAppName.toLowerCase() !== 'laravel'
        ? envAppName
        : 'SponsorMatch';

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) => {
        switch (true) {
            // Halaman publik & halaman auth utama mengatur layoutnya sendiri
            // (full-screen, tidak memakai kerangka sidebar/kartu starter kit):
            //   - landing/Index      : snap-scroll satu halaman penuh
            //   - auth/login/Index   : split kiri-ilustrasi + kanan-panel navy
            //   - auth/register/*    : full-screen navy (role pick + form per peran)
            //   - auth/otp/Index     : full-screen navy + kartu putih (verifikasi OTP)
            case name === 'landing/Index':
            case name === 'auth/login/Index':
            case name === 'auth/forgot-password/Index':
            case name === 'auth/reset-password/Index':
            case name === 'auth/register/Index':
            case name === 'auth/register/eo/Index':
            case name === 'auth/register/perusahaan/Index':
            case name === 'auth/otp/Index':
                return null;
            // Halaman status & verifikasi adalah halaman berdiri sendiri
            // (tanpa sidebar fitur yang justru sedang diblokir).
            case name.startsWith('account/'):
            case name.startsWith('verification/'):
                return null;
            case name.startsWith('admin/'):
                return AdminLayout;
            case name.startsWith('auth/'):
                return AuthLayout;
            case name.startsWith('settings/'):
                return [AppLayout, SettingsLayout];
            default:
                return AppLayout;
        }
    },
    withApp: (app) => {
        app.directive('focus', {
            mounted: (el: HTMLElement, shouldFocus) => {
                if (shouldFocus.value !== false) {
                    el.focus();
                }
            },
        });
    },
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on page load...
initializeTheme();

// This will listen for flash toast data from the server...
initializeFlashToast();
