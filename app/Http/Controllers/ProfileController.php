<?php

namespace App\Http\Controllers;

use App\Models\Agency;
use App\Models\FieldOffice;
use App\Models\User;
use App\Support\EmailChangeService;
use App\Support\ImisProfile;
use App\Support\PhilippineGeography;
use App\Support\ProfileOptions;
use App\Support\ProfileService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /** Session key: the account the duplicate notice is about. */
    private const DUPLICATE_ACCOUNT = 'profile.duplicate_account_id';

    /**
     * Show the one-time profile form shown after registration.
     */
    public function create(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Profile/Complete', [
            'options' => [...ProfileOptions::all(), 'fieldOffices' => FieldOffice::options(), 'agencies' => Agency::options()],
            'geography' => PhilippineGeography::nested(),
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
            ],
            // A CSC employee starts from their IMIS record; everyone else from a blank form.
            'prefill' => (object) ($user->hasCompletedProfile() ? [] : ImisProfile::prefill($user)),
            // A participant who just completed the gate has an unverified email
            // by construction. Derived from durable state (not a one-shot
            // flash) so the "Registration Successful" modal survives the resend
            // round-trip on the same page.
            'registration_complete' => $user->hasCompletedProfile() && ! $user->hasVerifiedEmail(),
            'duplicate_account' => $request->session()->get('duplicate_account'),
        ]);
    }

    /**
     * Show the editable profile for a participant who is already through the gate.
     */
    public function edit(Request $request): Response
    {
        $user = $request->user()->loadMissing('profile');

        return Inertia::render('Profile/Edit', [
            'options' => [...ProfileOptions::all(), 'fieldOffices' => FieldOffice::options(), 'agencies' => Agency::options()],
            'geography' => PhilippineGeography::nested(),
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
                'role_label' => $user->role->label(),
                'is_verified' => $user->email_verified_at !== null,
                // A change that is waiting on its link. Null once it is
                // confirmed, cancelled, or has outlived the link — the card
                // must not go on saying "check your inbox" about a message
                // whose link has already died.
                'pending_email' => EmailChangeService::isPending($user, (string) $user->pending_email)
                    ? $user->pending_email
                    : null,
                // Google-only accounts have no password to re-enter, so the
                // form asks for one only when there is one. Same rule the
                // controller enforces, read from the same place.
                'confirms_with_password' => $user->hasPassword(),
                'avatar' => $user->avatarUrl(),
                'has_google' => $user->hasGoogleAccount(),
                // Named in the card rather than a bare "Connected": the Google
                // address need not match the TRAINS one, so this is the only way
                // to notice the wrong account was connected.
                'google_email' => $user->google_email,
                // Drives the Linked Accounts card. Disconnect is hidden rather
                // than shown-and-refused when Google is the only way in, so the
                // card explains the situation instead of the participant
                // finding out by being turned down.
                'has_password' => $user->hasPassword(),
                'google_configured' => filled(config('services.google.client_id')),
                // Whether Sync from Google has anything to fetch. Connected is
                // not enough on its own — an account can be linked to a Google
                // identity that carries no photo, and a button that can only
                // ever answer "there is no photo on your Google account" is a
                // worse way to say so than not offering it.
                'google_photo_available' => $user->hasGoogleAccount() && filled($user->google_avatar_url),
            ],
            'profile' => $user->profile ? [
                ...$user->profile->only([
                    'first_name', 'middle_name', 'last_name', 'suffix', 'sex', 'civil_status',
                    'mobile_number', 'position_title', 'salary_grade', 'agency_id', 'organization_name', 'sector',
                    'region', 'province', 'city_municipality', 'field_office_id', 'position_level',
                    'employment_status', 'organization_address', 'food_restrictions_details',
                ]),
                'date_of_birth' => $user->profile->date_of_birth?->format('Y-m-d'),
                'is_pwd' => $user->profile->is_pwd ? 'Yes' : 'No',
                'updated_at' => $user->profile->updated_at?->toISOString(),
            ] : null,
        ]);
    }

    /**
     * Update an existing profile.
     */
    public function update(Request $request): RedirectResponse
    {
        ProfileService::save($request->user(), $this->validated($request), recordConsent: true);

        return back()->with('success', 'Your profile has been updated.');
    }

    /**
     * Save the profile and open up the rest of the system.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validated($request);
        $existing = $request->boolean('not_duplicate')
            ? null
            : ProfileService::existingAccount($request->user(), $validated);

        if ($existing) {
            // The id stays on the server: the page only ever learns the masked
            // address, and the reset below takes no input to tamper with.
            $request->session()->put(self::DUPLICATE_ACCOUNT, $existing->getKey());

            return self::duplicateNotice($existing);
        }

        $request->session()->forget(self::DUPLICATE_ACCOUNT);
        ProfileService::save($request->user(), $validated, recordConsent: true);

        // This is the moment a self-service registration is complete, so this
        // is when the verification email goes out — not at account creation,
        // where the draftable gate form could let the 60-minute link expire
        // before the participant finished. A verified user can only reach this
        // route before completing their profile, so the guard is cheap belt.
        if (! $request->user()->hasVerifiedEmail()) {
            $request->user()->sendEmailVerificationNotification();

            return redirect()->route('profile.complete');
        }

        return redirect()->intended(route('dashboard'))
            ->with('success', 'Your profile is complete — you can now register for trainings.');
    }

    /**
     * Mail a reset link to the account the duplicate notice named, and sign out
     * of this one so the link and the sign-in page are usable.
     */
    public function resetDuplicate(Request $request): RedirectResponse
    {
        $existing = User::find($request->session()->get(self::DUPLICATE_ACCOUNT));

        if (! $existing?->hasPassword() || $existing->isImisManaged()) {
            return redirect()->route('profile.complete');
        }

        if (Password::broker()->sendResetLink(['email' => $existing->email]) !== Password::RESET_LINK_SENT) {
            return self::duplicateNotice($existing)->withErrors([
                'duplicate_account' => 'The reset link could not be sent. Please try again in a minute.',
            ]);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with(
            'status',
            'A password reset link has been sent to '.ProfileService::maskedEmail($existing->email).'.'
        );
    }

    /** Back to the form, with the notice open. */
    private static function duplicateNotice(User $existing): RedirectResponse
    {
        return redirect()->route('profile.complete')->with('duplicate_account', [
            'email' => ProfileService::maskedEmail($existing->email),
            'can_reset' => $existing->hasPassword() && ! $existing->isImisManaged(),
        ]);
    }

    /**
     * Shared by the first-time gate and later edits.
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        // The field rules live with the service so the HRD editor cannot drift
        // from what the participant's own form enforces. Consent is the one
        // rule that belongs only here — nobody can accept it on the
        // participant's behalf.
        $validated = $request->validate([
            ...ProfileService::rules($request->all()),
            'consent' => ['accepted'],
        ], [
            ...ProfileService::messages(),
            'consent.accepted' => 'You must give consent for the processing of your personal data to continue.',
        ]);

        // Sector and field office follow the picked agency rather than the post.
        return ProfileService::resolveEmployer($validated);
    }
}
