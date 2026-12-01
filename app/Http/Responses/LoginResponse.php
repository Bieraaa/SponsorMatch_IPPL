<?php

namespace App\Http\Responses;

use App\Support\AccountRedirect;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Symfony\Component\HttpFoundation\Response;

/**
 * Response login kustom.
 *
 * Akun suspended/banned boleh login untuk melihat halaman status, sehingga
 * response ini TIDAK memakai `intended()` untuk mereka — kalau tidak, mereka
 * akan dipantulkan ke halaman fitur yang justru diblokir.
 */
class LoginResponse implements LoginResponseContract
{
    /**
     * @param  Request  $request
     */
    public function toResponse($request): Response
    {
        if ($request->wantsJson()) {
            return new JsonResponse(['two_factor' => false]);
        }

        $user = $request->user();

        if ($user === null) {
            return redirect()->route('login');
        }

        $destination = AccountRedirect::recoverThenRouteFor($user);
        $user->refresh();

        if ($user->canUseMainFeatures()) {
            return redirect()->intended($destination);
        }

        return redirect()->to($destination);
    }
}
