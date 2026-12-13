<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Penolakan gate fitur/langganan.
 *
 * Kode error dibedakan supaya frontend bisa memberi pesan yang tepat:
 *   - quota_exhausted  → kuota Gratis habis, tawarkan upgrade
 *   - premium_required → fitur memang khusus Premium
 *
 * Web: redirect ke halaman Billing + toast.
 * JSON: 403 dengan `code`, `feature`, dan `billing_url`.
 */
class FeatureGateException extends Exception
{
    public const QUOTA_EXHAUSTED = 'quota_exhausted';

    public const PREMIUM_REQUIRED = 'premium_required';

    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly string $feature,
    ) {
        parent::__construct($message);
    }

    public static function quotaExhausted(string $feature, int $limit): self
    {
        $label = self::label($feature);

        return new self(
            self::QUOTA_EXHAUSTED,
            "Kuota mingguan {$label} akun Reguler sudah habis ({$limit} dari {$limit}). "
                .'Kuota terisi ulang setiap Senin pukul 00.00 WIB, atau perbarui ke Premium untuk melanjutkan.',
            $feature,
        );
    }

    public static function premiumRequired(string $feature): self
    {
        $label = self::label($feature);

        return new self(
            self::PREMIUM_REQUIRED,
            "Fitur {$label} khusus akun Premium. Perbarui langganan untuk melanjutkan.",
            $feature,
        );
    }

    /**
     * Render otomatis oleh Laravel exception handler.
     */
    public function render(Request $request): Response
    {
        if ($request->expectsJson()) {
            return new JsonResponse([
                'message' => $this->getMessage(),
                'code' => $this->errorCode,
                'feature' => $this->feature,
                'billing_url' => route('billing.index'),
            ], 403);
        }

        Inertia::flash('toast', [
            'type' => 'error',
            'message' => $this->getMessage(),
        ]);

        return redirect()->route('billing.index');
    }

    private static function label(string $feature): string
    {
        return (string) config(
            "subscription.feature_labels.{$feature}",
            $feature,
        );
    }
}
