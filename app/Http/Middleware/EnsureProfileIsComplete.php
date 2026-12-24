<?php

namespace App\Http\Middleware;

use App\Support\ParticipantView;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Holds a signed-in participant on the profile form until it is filled in.
 *
 * Applied to the authenticated area, so the gate cannot be skipped by typing a
 * URL. The profile form and logout are naturally exempt — they are not behind
 * this middleware.
 */
class EnsureProfileIsComplete
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Staff need a participant profile only once they switch to that view.
        if ($user?->role->isStaff() && ! ParticipantView::active()) {
            return $next($request);
        }

        if ($user && ! $user->hasCompletedProfile()) {
            return redirect()->route('profile.complete');
        }

        return $next($request);
    }
}
