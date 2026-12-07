<?php

namespace App\Enums;

enum UserRole: string
{
    case SdpStaff = 'sdp_staff';
    case LgaOfficer = 'lga_officer';
    case StateOfficer = 'state_officer';
    case FederalOfficer = 'federal_officer';
    case Admin = 'admin';
    /** Runs the platform: manages organizations and their plans. Belongs to no organization and sees none of their data. */
    case Owner = 'owner';
    /** Holds one of an organization's own roles, scoped to a unit or the whole organization (users.role_id says which). */
    case Officer = 'officer';
    /** Holds one of an organization's own roles, scoped to one facility (users.role_id says which). */
    case Staff = 'staff';

    /** The users column anchoring this role in the hierarchy; null for federal officers, admins and the owner. */
    public function nodeColumn(): ?string
    {
        return match ($this) {
            self::SdpStaff, self::Staff => 'facility_id',
            self::LgaOfficer => 'lga_id',
            self::StateOfficer => 'state_id',
            self::Officer => 'org_unit_id',
            self::FederalOfficer, self::Admin, self::Owner => null,
        };
    }

    /** One of the default template's five roles (users.role is then also the role's key). */
    public function isSystem(): bool
    {
        return in_array($this, self::organizationRoles(), true);
    }

    /** @return list<self> the default template's roles inside an organization */
    public static function organizationRoles(): array
    {
        return [self::SdpStaff, self::LgaOfficer, self::StateOfficer, self::FederalOfficer, self::Admin];
    }
}
