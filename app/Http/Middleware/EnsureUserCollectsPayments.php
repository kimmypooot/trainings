<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gates the money screens on `User::collectsPayments()`.
 *
 * The one place in the app where authorisation is not a plain role list. The
 * Field Office, HRD and superadmin carry it by role — the Field Office scoped
 * to its own jurisdiction — and the collecting-officer designation can still
 * grant it to a role that does not, which a role list cannot express.
 */
class EnsureUserCollectsPayments
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user && $user->role->isStaff(), 403, 'This area is for CSC staff.');

        abort_unless(
            $user->collectsPayments(),
            403,
            'Payments are handled by the Field Office and the Human Resource Division.'
        );

        return $next($request);
    }
}
