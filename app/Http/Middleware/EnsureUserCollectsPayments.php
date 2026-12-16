<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gates the money screens on `User::collectsPayments()`.
 *
 * The Field Office, HRD and superadmin carry it by role, the Field Office
 * scoped to its own jurisdiction. It reads the predicate rather than taking a
 * role list so the routes, the sidebar flag and the controllers that check
 * money inline all ask the one question and cannot disagree.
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
