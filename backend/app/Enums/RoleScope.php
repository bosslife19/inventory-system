<?php

namespace App\Enums;

/** Where a role's holder works: the whole organization, one unit and everything below it, or one facility. */
enum RoleScope: string
{
    case Organization = 'organization';
    case Unit = 'unit';
    case Facility = 'facility';
}
