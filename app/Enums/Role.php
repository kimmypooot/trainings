<?php

namespace App\Enums;

enum Role: string
{
    case Participant = 'participant';
    case FieldOffice = 'field-office';
    case CollectingOfficer = 'collecting-officer';
    case Admin = 'admin';
    case Management = 'management';
    case SuperAdmin = 'superadmin';

    public function label(): string
    {
        return match ($this) {
            self::Participant => 'Participant',
            self::FieldOffice => 'Field Office',
            self::CollectingOfficer => 'Collecting Officer',
            self::Admin => 'Administrator',
            self::Management => 'Management',
            self::SuperAdmin => 'Super Administrator',
        };
    }

    /**
     * Roles that administer the system rather than take trainings.
     *
     * @return array<int, self>
     */
    public static function staff(): array
    {
        return [
            self::FieldOffice, self::CollectingOfficer,
            self::Admin, self::Management, self::SuperAdmin,
        ];
    }

    public function isStaff(): bool
    {
        return in_array($this, self::staff(), true);
    }

    /**
     * The region-wide money roles: HRD and superadmin.
     *
     * They reach every office's payments by virtue of the job, and they alone
     * keep the region's bank deposit details (User::managesPaymentSettings()).
     * The Field Office also handles payments by role, but only within its own
     * jurisdiction, which is why it is not in this list — see
     * User::collectsPayments(), the predicate the routes actually check.
     *
     * @return array<int, self>
     */
    public static function financial(): array
    {
        return [self::Admin, self::SuperAdmin];
    }

    /**
     * Who holds the pen on the trainings themselves — creating them, editing
     * them, rescheduling them, and moving participants between runs.
     *
     * The same pair the trainings route group names. It exists as a predicate
     * because screens open to every staff role now have to decide whether to
     * offer those actions: the roster is read by field offices and management,
     * who may see it but not reschedule from it, and a button that 403s is
     * worse than no button.
     */
    public function managesTrainings(): bool
    {
        return $this === self::Admin || $this === self::SuperAdmin;
    }

    /**
     * Who manages the physical-OR request queue and its GCash/delivery
     * settings. Delivery of receipts is HRD admin work — it is not a payment
     * the collecting officer touches, so it deliberately shares the trainings
     * roles rather than the financial() ones.
     */
    public function handlesPhysicalOrRequests(): bool
    {
        return $this === self::Admin || $this === self::SuperAdmin;
    }
}
