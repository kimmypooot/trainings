<?php

namespace App\Http\Controllers\Auth;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Jobs\ImportGoogleAvatar;
use App\Models\FieldOffice;
use App\Models\User;
use App\Support\ActingFieldOffice;
use App\Support\ActivityLogger;
use App\Support\GoogleAvatarFetcher;
use App\Support\ImisProfile;
use App\Support\ImisStaff;
use App\Support\ImisStaffSync;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Signs staff in from the IMIS portal. IMIS sends the browser to /sso with a
 * one-time token; the page shows the splash and posts it back here, and this
 * redeems it server-to-server at IMIS, which says who it was issued for, what
 * role they hold in TRAINS (`role_code`, a staff Role value) and which
 * organizational unit they belong to.
 *
 * IMIS is the only place staff are managed. The account here is linked by
 * `imis_user_id` (else once by email), created on first sign-in, and has its
 * name, email, role and field office rewritten from IMIS on every sign-in. It
 * has no password to use. Participants are external, are not in IMIS, and
 * never sign in this way: only the staff roles can be granted from IMIS.
 *
 * Staff don't complete a profile (see EnsureProfileIsComplete), so none is made.
 */
class ImisSsoController extends Controller
{
    /**
     * Where IMIS sends the browser. Shows the splash straight away; the page
     * posts the token back to store() while it stays up.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        $token = $request->query('sso_token');

        // Already signed in and no new token: nothing to do. A token is a new IMIS
        // sign-in, which store() lets replace the session the browser still holds.
        if (Auth::check() && ! (is_string($token) && $token !== '')) {
            return redirect()->route(Auth::user()->role->isStaff() ? 'admin.dashboard' : 'dashboard');
        }

        if (! config('services.imis.sso_url') || ! is_string($token) || $token === '') {
            return $this->refuse('Single sign-on is not available. Please sign in below.');
        }

        return Inertia::render('Auth/ImisSso', ['token' => $token]);
    }

    public function store(Request $request): RedirectResponse
    {
        // A token from IMIS is a new sign-in: whoever's session the browser still
        // holds (one IMIS could not end, say) must not stay signed in as them.
        if (Auth::check()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
        }

        $url = config('services.imis.sso_url');
        $token = $request->input('sso_token');

        if (! $url || ! is_string($token) || $token === '') {
            return $this->refuse('Single sign-on is not available. Please sign in below.');
        }

        try {
            $response = Http::asForm()->timeout(10)->post($url, [
                'token' => $token,
                'audience' => config('services.imis.audience'),
            ]);
        } catch (Throwable $e) {
            Log::warning('IMIS sign-in failed', ['message' => $e->getMessage()]);

            return $this->refuse('IMIS could not be reached. Please sign in below.');
        }

        $imis = $response->successful() && $response->json('success') === true ? $response->json('user') : null;

        if (! is_array($imis) || ! is_int($imis['id'] ?? null) || ! is_string($imis['email'] ?? null) || $imis['email'] === '') {
            return $this->refuse('Your IMIS sign-in could not be used here. Please sign in below.');
        }

        // Every CSC employee may take trainings, so no TRAINS role in IMIS means
        // participant, not refused.
        $role = ImisStaff::roleFor($imis) ?? Role::Participant;

        $office = $role === Role::Participant ? null : ImisStaff::fieldOffice($imis);

        if ($role === Role::FieldOffice && $office === null) {
            return $this->refuse('Your IMIS office does not match a TRAINS field office. Please contact your administrator.');
        }

        $user = $this->account($imis, $role);

        if ($user === false) {
            return $this->refuse('Your account clashes with an existing TRAINS account. Please contact your administrator.');
        }

        // One the sync switched off comes back with the role IMIS has just confirmed.
        if ($user && ! $user->is_active && $user->imis_access_ended_at === null) {
            return $this->refuse('This account has been deactivated. Contact the CSC administrator.');
        }

        if ($user && ! $role->isStaff() && ImisStaffSync::isLastActiveSuperAdmin($user)) {
            return $this->refuse('You are the last super administrator and IMIS no longer gives you that role. Please contact your administrator.');
        }

        $user ??= new User;

        $user->forceFill([
            'imis_user_id' => $imis['id'],
            ...ImisStaff::details($imis, $role, $office, $user),
            'email_verified_at' => $user->email_verified_at ?? now(),
            'is_active' => true,
            'imis_access_ended_at' => null,
            'last_login_at' => now(),
        ]);

        // No password: staff sign in through IMIS, so there is nothing to type.
        $user->save();

        // No causer: the grant was made in IMIS, not by anyone here.
        if ($user->wasRecentlyCreated) {
            ActivityLogger::record(
                'user.created',
                $user,
                sprintf('%s added as %s on their first IMIS sign-in.', $user->name, $role->label()),
                [
                    'role' => $role->value,
                    'field_office_id' => $user->field_office_id,
                    'imis_user_id' => $user->imis_user_id,
                    'imis_office' => $imis['office_code'] ?? null,
                ],
            );
        }

        $this->importPhoto($user, $imis);

        // Never a reason to fail the sign-in.
        rescue(fn () => ImisProfile::refreshPost($user));

        Auth::login($user);
        $request->session()->regenerate();

        // A field-office user who also heads other offices by designation works
        // as one at a time (the header switcher); see ActingFieldOffice.
        ActingFieldOffice::remember($role === Role::FieldOffice ? [$office->id, ...$this->headedOffices($imis)] : []);

        // So signing out of IMIS can end this session (ImisSsoLogoutController).
        if (is_string($imis['sid'] ?? null) && strlen($imis['sid']) === 64) {
            try {
                DB::table('imis_sessions')->insert([
                    'sid_hash' => hash('sha256', $imis['sid']),
                    'session_id' => $request->session()->getId(),
                    'created_at' => now(),
                ]);
            } catch (Throwable $e) {
                // Only the sign-out link is lost; the person still signs in.
                Log::warning('IMIS session could not be recorded', ['message' => $e->getMessage()]);
            }
        }

        return $role->isStaff()
            ? redirect()->intended(route('admin.dashboard'))
            : redirect()->route('dashboard');
    }

    /**
     * The account for this IMIS user: by its IMIS id, else an unlinked one with
     * the same email. Null when there is none (one is created); false when it is
     * linked to someone else, or is a participant's and either IMIS grants a
     * staff role (a matching address must never promote) or the address was
     * never verified (anybody could have typed it).
     */
    private function account(array $imis, Role $role): User|false|null
    {
        if ($linked = User::where('imis_user_id', $imis['id'])->first()) {
            return $linked;
        }

        $match = User::where('email', $imis['email'])->first();

        if ($match === null) {
            return null;
        }

        if ($match->imis_user_id !== null) {
            return false;
        }

        return $match->role->isStaff() || (! $role->isStaff() && $match->hasVerifiedEmail()) ? $match : false;
    }

    /**
     * The TRAINS offices IMIS says the person heads besides their own. One that
     * does not match a TRAINS office (no `imis_code`) is left out and logged.
     *
     * @return list<int>
     */
    private function headedOffices(array $imis): array
    {
        $codes = collect($imis['headed_offices'] ?? [])
            ->filter(fn ($entry) => is_array($entry) && is_string($entry['code'] ?? null) && in_array($entry['type'] ?? null, ['field_office', 'satellite_office'], true))
            ->pluck('code');

        $found = FieldOffice::whereIn('imis_code', $codes)->get(['id', 'imis_code']);

        foreach ($codes->diff($found->pluck('imis_code')) as $missing) {
            Log::warning('IMIS names an office this person heads that has no TRAINS field office', ['imis_code' => $missing, 'imis_user_id' => $imis['id']]);
        }

        return $found->pluck('id')->all();
    }

    /**
     * Copy the person's IMIS photo once, like a Google photo (see
     * ImportGoogleAvatar): TRAINS keeps its own copy rather than linking to the
     * IMIS host. Run inside the sign-in rather than queued, unlike a Google
     * photo: IMIS has just answered the token request so it is up, the fetch is
     * capped (see GoogleAvatarFetcher), the person is watching the splash, and
     * the header should show the photo on the first page rather than whenever a
     * queue worker next runs. A failure just leaves initials. It never replaces
     * a photo the person already has.
     */
    private function importPhoto(User $user, array $imis): void
    {
        $url = $imis['photo_url'] ?? null;

        if (is_string($url) && blank($user->avatar_path) && GoogleAvatarFetcher::isImisUrl($url)) {
            ImportGoogleAvatar::dispatchSync($user->id, $url, 'imis');
        }
    }

    private function refuse(string $message): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['form' => $message]);
    }
}
