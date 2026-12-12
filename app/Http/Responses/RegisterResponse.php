<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\RegisterResponse as RegisterResponseContract;
use Symfony\Component\HttpFoundation\Response;

/**
 * Response setelah pendaftaran berhasil.
 *
 * Response bawaan Fortify memakai `redirect()->intended(...)`, yang bisa
 * mengarahkan user ke URL lain kalau ada "intended URL" di session.
 * Karena pendaftaran kita selalu harus lanjut ke VERIFIKASI EMAIL,
 * kita buat response sendiri yang selalu mengarah ke halaman OTP.
 */
class RegisterResponse implements RegisterResponseContract
{
    /**
     * @param  Request  $request
     */
    public function toResponse($request): Response
    {
        if ($request->wantsJson()) {
            return new JsonResponse('', 201);
        }

        return redirect()->route('otp.show');
    }
}
