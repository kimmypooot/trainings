<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\ParticipantView;
use Illuminate\Http\RedirectResponse;

/**
 * "Switch to Participant". Going back needs no route of its own: opening any
 * staff page does it (EnsureUserIsStaff).
 */
class ParticipantViewController extends Controller
{
    public function __invoke(): RedirectResponse
    {
        ParticipantView::enter();

        return redirect()->route('dashboard');
    }
}
