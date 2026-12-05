<?php

namespace App\Http\Middleware;

use App\Exceptions\CustomerAccountException;
use App\Models\CustomerAccount;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route /customer/* hanya untuk token akun toko online. Token staf ditolak 403. Akun yang dinonaktifkan
 * admin ditolak AKUN_NONAKTIF dan token yang dipakai dicabut.
 */
class EnsureCustomerAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $account = $request->user();

        if (! $account instanceof CustomerAccount) {
            return response()->json([
                'code' => 'AKSES_DITOLAK',
                'message' => 'Endpoint ini khusus akun pelanggan toko online.',
            ], 403);
        }

        if (! $account->is_active) {
            $token = $account->currentAccessToken();

            if ($token instanceof PersonalAccessToken) {
                $token->delete();
            }

            return CustomerAccountException::inactive()->render($request);
        }

        return $next($request);
    }
}
