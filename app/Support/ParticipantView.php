<?php

namespace App\Support;

use Illuminate\Support\Facades\Auth;

/**
 * A staff member using TRAINS as a participant: the "Switch to Participant" view.
 *
 * It changes what they are shown, never what they may do; routes still answer
 * to the role. Kept in the session, and ended by opening any staff page
 * (EnsureUserIsStaff), so the menu always matches the page.
 */
class ParticipantView
{
    private const KEY = 'participant_view';

    public static function enter(): void
    {
        session()->put(self::KEY, true);
    }

    public static function leave(): void
    {
        session()->forget(self::KEY);
    }

    public static function active(): bool
    {
        return session()->get(self::KEY, false) === true && Auth::user()?->role->isStaff();
    }
}
