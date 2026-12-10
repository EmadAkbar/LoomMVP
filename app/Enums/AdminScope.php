<?php

namespace App\Enums;

/**
 * Which members an admin may see and manage. Set by the super admin.
 */
enum AdminScope: string
{
    /** Every member on the platform. */
    case All = 'all';

    /** Only members the admin added, or that the super admin assigned to them. */
    case Assigned = 'assigned';
}
