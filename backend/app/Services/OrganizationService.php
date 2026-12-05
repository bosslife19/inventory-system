<?php

namespace App\Services;

use App\Enums\Plan;
use App\Enums\UserRole;
use App\Models\Facility;
use App\Models\Organization;
use App\Models\User;
use App\Support\AccountMail;
use App\Support\AuditLog;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * The platform owner's side: setting up a partner organization (with its
 * stores and first admin), changing its details or plan, suspending it.
 * Its admins then run everything inside it themselves.
 */
class OrganizationService
{
    public function __construct(private readonly UserAdminService $accounts) {}

    /**
     * @param  array<string, mixed>  $data  validated by SaveOrganizationRequest
     * @return array{Organization, User|null, string|null} the organization, its first admin and that admin's temporary password
     */
    public function create(array $data, User $owner): array
    {
        return DB::transaction(function () use ($data, $owner) {
            $organization = Organization::create(collect($data)->except('admin')->all());
            Facility::ensureStores($organization->id);
            AuditLog::record('organization.created', "Organization {$organization->name} set up on the {$organization->plan->value} plan", $organization, actor: $owner);

            [$admin, $password] = isset($data['admin'])
                ? $this->addAdmin($organization, $data['admin'], $owner)
                : [null, null];

            return [$organization, $admin, $password];
        });
    }

    /**
     * Self sign-up (POST /auth/register): a new organization on a 30-day
     * trial, with the person signing up as its first admin on the password
     * they chose. They're sent a link to confirm their email, and can do
     * nothing else until they have (EnsureAccountUsable).
     *
     * @param  array{organization_name: string, name: string, email: string, password: string, phone?: string|null}  $data
     * @return array{Organization, User}
     */
    public function signUp(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $organization = Organization::create([
                'name' => $data['organization_name'],
                'plan' => Plan::Trial,
                'contact_name' => $data['name'],
                'contact_email' => $data['email'],
                'contact_phone' => $data['phone'] ?? null,
            ]);
            Facility::ensureStores($organization->id);

            $admin = Tenant::run($organization, fn () => User::create([
                'organization_id' => $organization->id,
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
                'role' => UserRole::Admin,
                'is_active' => true,
                'must_change_password' => false,
            ]));
            AuditLog::record('organization.signed_up', "{$admin->name} ({$admin->email}) signed up {$organization->name} on a trial to {$organization->trial_ends_at->toDateString()}", $organization, actor: $admin);
            AccountMail::verifyEmail($admin);

            return [$organization, $admin];
        });
    }

    /** @param  array<string, mixed>  $data  validated by SaveOrganizationRequest */
    public function update(Organization $organization, array $data, User $owner): Organization
    {
        return DB::transaction(function () use ($organization, $data, $owner) {
            $organization->update($data);
            if ($changes = AuditLog::diff($organization)) {
                AuditLog::record('organization.updated', "Organization {$organization->name} changed", $organization, changes: $changes, actor: $owner);
            }
            if ($organization->wasChanged('is_active') && ! $organization->is_active) {
                // Their tokens already stop working (EnsureAccountUsable); this also forgets their phones.
                DB::table('personal_access_tokens')->where('tokenable_type', User::class)
                    ->whereIn('tokenable_id', $organization->users()->select('id'))->delete();
                $organization->users()->update(['fcm_token' => null]);
            }

            return $organization;
        });
    }

    /**
     * @param  array{name: string, email: string}  $data
     * @return array{User, string} the admin and their temporary password, shown once
     */
    public function addAdmin(Organization $organization, array $data, User $owner): array
    {
        return Tenant::run($organization, fn () => $this->accounts->create(
            ['name' => $data['name'], 'email' => $data['email'], 'role' => UserRole::Admin->value], $owner,
        ));
    }
}
