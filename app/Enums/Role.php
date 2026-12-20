<?php

namespace App\Enums;

/**
 * The platform roles from section 4. "Visitor" is any unauthenticated user
 * and therefore has no stored role.
 */
enum Role: string
{
    case Buyer = 'buyer';
    case Organizer = 'organizer';
    case BoxOffice = 'box_office';
    case Gate = 'gate';
    case SuperAdmin = 'super_admin';

    /** Roles an organizer may create for their own staff. */
    public static function staffRoles(): array
    {
        return [self::BoxOffice, self::Gate];
    }

    public function isStaff(): bool
    {
        return in_array($this, self::staffRoles(), true);
    }
}
