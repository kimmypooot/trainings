<?php

namespace App\Models;

use App\Enums\Role;
use App\Notifications\ResetPassword;
use App\Notifications\VerifyEmail;
use App\Support\ActingFieldOffice;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property Role $role
 * @property bool $is_active
 * @property CarbonImmutable|null $imis_access_ended_at
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $profile_completed_at
 * @property Carbon|null $last_login_at
 * @property-read Profile|null $profile
 * @property-read FieldOffice|null $fieldOffice
 * @property-read EloquentCollection<int, Registration> $registrations
 * @property-read int|null $total_registrations  withCount() on the participant directory
 * @property-read int|null $active_registrations
 * @property-read int|null $settled_registrations
 *
 * Larastan reads casts from the `$casts` property, not from the `casts()`
 * method this model uses, so it falls back to the column type and every
 * `$user->role->…` call reads as a method call on a string. The column is cast
 * to the enum on line 55; this says so in the one place the analyser looks.
 * It is a declaration of what the property is, not a suppression of the check —
 * a wrong role comparison still fails here.
 */
#[Fillable(['name', 'email', 'password', 'google_id', 'google_email'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmailContract
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Database defaults are not reflected on a freshly created model instance,
     * so the role is defaulted here too.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'role' => Role::Participant->value,
        // Same reason as the role, and it bites harder: a brand-new Google
        // sign-up is checked for `is_active` in the same request it is created
        // in, and an unset attribute reads as false — turning every first-time
        // Google sign-up away as "deactivated".
        'is_active' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'pending_email_requested_at' => 'datetime',
            'profile_completed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'is_active' => 'boolean',
            'imis_access_ended_at' => 'immutable_datetime',
        ];
    }

    /**
     * Whether this staff member handles payments.
     *
     * By role, and only by role: the Field Office within its jurisdiction, and
     * HRD and the superadmin across the region. There used to be a
     * collecting-officer designation on top — a tick-box a superadmin set per
     * account — and it is gone. Every staff account is an IMIS employee from a
     * field office, the ORD or HRD, and the offices that take money take it by
     * job, so the box only ever had two effects: an office whose account was
     * never ticked silently had no refund account numbers, and an account on
     * any other role could be handed the Payments screen. The scoping is
     * unchanged: `scopedFieldOfficeId()` still narrows every money screen,
     * proof and decision endpoint to the Field Office's own participants.
     *
     * Management touches no money; the region's deposit details stay narrower
     * still (managesPaymentSettings(), HRD only). The collecting-officer role
     * that preceded the designation is gone as well, in TRAINS and in IMIS.
     */
    public function collectsPayments(): bool
    {
        return $this->role === Role::FieldOffice
            || in_array($this->role, Role::financial(), true);
    }

    /**
     * Whether this user may change the bank account participants pay into.
     *
     * One row for the whole region, printed on every payment prompt and every
     * approval notification, so it is HRD's to keep rather than every account
     * that verifies payments. Once the Field Office handled payments by role,
     * leaving it behind collectsPayments() would have made the region's
     * account number editable from every office.
     */
    public function managesPaymentSettings(): bool
    {
        return in_array($this->role, Role::financial(), true);
    }

    /**
     * Whether this user may read a refund payee's full bank account number.
     *
     * Everyone who handles payments disburses refunds, so everyone who handles
     * payments may read the number they are paying into: the Field Office for
     * its own participants (the refund screens are scoped like every other
     * money screen), HRD and the superadmin for the region. It was narrower
     * once, behind the collecting-officer designation, which in practice meant
     * the office cutting the transfer could not see where to send it until a
     * superadmin ticked a box. Everyone else — Management — sees it masked.
     */
    public function seesBankDetails(): bool
    {
        return $this->collectsPayments();
    }

    /**
     * Whether this account is linked to a Google identity.
     */
    public function hasGoogleAccount(): bool
    {
        return filled($this->google_id);
    }

    /**
     * Whether this account can be signed in to without Google.
     *
     * `password` is nullable because an account created through Google never
     * set one. Anything that would remove the Google identity has to check
     * this first, or it locks the participant out.
     */
    public function hasPassword(): bool
    {
        return filled($this->password);
    }

    /**
     * The photo to render, or null to fall back to initials.
     *
     * There is one photo and one place it lives. A photo imported from a
     * linked Google account is stored here like any other, so nothing at
     * render time needs to know where it came from — see
     * App\Jobs\ImportGoogleAvatar for why the Google image is copied rather
     * than linked.
     *
     * The file is on the private disk, so its URL is the authorising stream
     * route, keyed by `updated_at` to bust the browser cache when the photo is
     * replaced.
     */
    public function avatarUrl(): ?string
    {
        if (blank($this->avatar_path)) {
            return null;
        }

        return route('profile.photo.show', [
            'user' => $this->getKey(),
            'v' => $this->updated_at?->timestamp,
        ]);
    }

    /**
     * The given name to greet this account by, or null if there is nothing to
     * greet — callers drop the name rather than address an empty string.
     *
     * Read off `users.name` rather than the profile on purpose. The column is
     * already composed from the profile as "First M. Last Suffix" (see
     * ProfileController), so its first word is the given name for participants
     * and works for staff and Google accounts too — and it is loaded with the
     * user, so a greeting shared on every request costs no extra query.
     *
     * Title-cased because most accounts store the name upper-cased, which reads
     * as shouting in a greeting.
     */
    public function firstName(): ?string
    {
        $given = Str::of($this->name)->trim()->explode(' ')->first();

        return filled($given) ? Str::title($given) : null;
    }

    /**
     * Staff whose account is managed in IMIS, so they have no TRAINS password or
     * Google sign-in. Off while IMIS sign-in is not configured, and never for a
     * Super Administrator, who keeps the password as the break-glass way in.
     * Participants are external and unaffected.
     */
    public function isImisManaged(): bool
    {
        return filled(config('services.imis.sso_url'))
            && $this->role->isStaff()
            && $this->role !== Role::SuperAdmin;
    }

    /**
     * Someone IMIS vouches for as a CSC employee: every staff account, and
     * anyone who signs in from IMIS without a TRAINS role. They are not charged
     * training fees, so this is never taken from the agency a person picks on
     * their own profile.
     */
    public function isCscEmployee(): bool
    {
        return $this->role->isStaff() || $this->imis_user_id !== null;
    }

    public function isParticipant(): bool
    {
        return $this->role === Role::Participant;
    }

    /**
     * The office a *staff* account is limited to — not the participant's own
     * office, which lives on their profile.
     *
     * Annotated, unlike its neighbours, because it is read for a name
     * (`fieldOffice?->name`) rather than just compared or counted. Without the
     * generic the relation resolves to a bare Model and the read looks like an
     * undefined property, which is the single biggest line item in the PHPStan
     * baseline. This is the type the relation has always had, written down.
     *
     * @return BelongsTo<FieldOffice, $this>
     */
    public function fieldOffice(): BelongsTo
    {
        return $this->belongsTo(FieldOffice::class);
    }

    /**
     * The office this user is working as: the active one for a concurrent
     * field-office user (see ActingFieldOffice), otherwise their own. What
     * the screens name as "scoped to", so the label matches the data.
     */
    public function workingFieldOffice(): ?FieldOffice
    {
        $activeId = ActingFieldOffice::activeId($this);

        return $activeId !== null ? FieldOffice::find($activeId) : $this->fieldOffice;
    }

    /**
     * Whether this user only sees the participants of one field office.
     *
     * Applies to the field-office role alone: HRD, management, and superadmin
     * see the whole region.
     */
    public function isScopedToFieldOffice(): bool
    {
        return $this->role === Role::FieldOffice;
    }

    /**
     * The office id this user is limited to, or null when unrestricted.
     *
     * A field-office user with no office assigned resolves to 0, which matches
     * nothing — failing closed rather than exposing every participant.
     */
    public function scopedFieldOfficeId(): ?int
    {
        if (! $this->isScopedToFieldOffice()) {
            return null;
        }

        // A concurrent field-office user works as one of their offices at a time,
        // and sees nothing until they have chosen which.
        if (ActingFieldOffice::needsChoice($this)) {
            return 0;
        }

        return ActingFieldOffice::activeId($this) ?? $this->field_office_id ?? 0;
    }

    /**
     * The participant's stable check-in token, minted on first use.
     */
    public function ensureQrToken(): string
    {
        if (! $this->qr_token) {
            $this->forceFill(['qr_token' => Str::random(32)])->save();
        }

        return $this->qr_token;
    }

    /**
     * Invalidate the current code and issue a new one.
     */
    public function regenerateQrToken(): string
    {
        $this->forceFill(['qr_token' => Str::random(32)])->save();

        return $this->qr_token;
    }

    /**
     * Everyone who takes trainings: participant accounts, and staff who have
     * registered for one.
     */
    public function scopeTrainees(Builder $query): Builder
    {
        return $query->where(fn (Builder $user) => $user
            ->where('role', Role::Participant)
            ->orWhereHas('registrations'));
    }

    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class);
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(Registration::class);
    }

    public function hasCompletedProfile(): bool
    {
        return $this->profile_completed_at !== null;
    }

    /**
     * Send the password reset link through the app's branded notification.
     *
     * Called by the password broker during a reset request; the email address
     * rides along so the reset page can be pre-filled without the visitor
     * retyping it.
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPassword($token, $this->email));
    }

    /**
     * The verification email, through the app's branded notification.
     *
     * Overriding the trait method is what keeps the framework's auto-sent
     * verification link (fired by the Registered event when a model implements
     * MustVerifyEmail) looking like every other email this office sends.
     */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmail);
    }
}
