<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Staff can also be participants, so nobody decides on their own record:
 * registration, fee, attendance, request or certificate. Checked in the
 * services, which every screen, bulk action and scanner goes through.
 */
class OwnRecord
{
    public const MESSAGE = 'This is your own record. Ask another officer to do this for you.';

    public static function refuse(User $officer, ?int $participantId, string $key): void
    {
        if ((int) $officer->getKey() === $participantId) {
            throw ValidationException::withMessages([$key => self::MESSAGE]);
        }
    }
}
