<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\RoleScope;
use App\Enums\UserRole;
use App\Models\Concerns\BelongsToOrganization;
use App\Support\DefaultHierarchy;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use BelongsToOrganization, HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    /** Match the column defaults, so a freshly created model reads them without a refresh. */
    protected $attributes = [
        'is_active' => true,
        'must_change_password' => false,
    ];

    protected $fillable = [
        'organization_id',
        'name',
        'email',
        'password',
        'role',
        'role_id',
        'facility_id',
        'lga_id',
        'state_id',
        'org_unit_id',
        'fcm_token',
        'is_active',
        'must_change_password',
        'email_verified_at',
        'created_by',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'fcm_token',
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
            'password' => 'hashed',
            'role' => UserRole::class,
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // creating / updating rather than saving: BelongsToOrganization fills organization_id on creating, first.
        static::creating(fn (User $user) => $user->syncRole());
        static::updating(fn (User $user) => $user->syncRole());
    }

    /**
     * Keep role (the kind clients route on) and role_id (the organization's
     * role) together, and place default-template officers on their unit from
     * their LGA / state. Saving a default role by its key alone finds its
     * role; saving an organization's own role sets role to officer / staff.
     */
    private function syncRole(): void
    {
        if ($this->organization_id === null || $this->role === UserRole::Owner) {
            return;
        }

        if ($this->isDirty('role_id') && $this->role_id !== null) {
            $role = Role::withoutGlobalScope(Role::ORGANIZATION_SCOPE)->find($this->role_id);
            $this->role = $role?->key ? UserRole::from($role->key) : ($role?->scope === RoleScope::Facility ? UserRole::Staff : UserRole::Officer);
        } elseif ($this->role?->isSystem() && ($this->role_id === null || $this->isDirty('role'))) {
            $this->role_id = DefaultHierarchy::roleId($this->organization_id, $this->role->value);
        }

        if ($this->role?->isSystem() && ($this->org_unit_id === null || $this->isDirty(['role', 'role_id', 'lga_id', 'state_id']))) {
            $key = match ($this->role) {
                UserRole::FederalOfficer => 'national',
                UserRole::StateOfficer => $this->state_id ? "state:{$this->state_id}" : null,
                UserRole::LgaOfficer => $this->lga_id ? "lga:{$this->lga_id}" : null,
                default => null,
            };
            $this->org_unit_id = $key ? DefaultHierarchy::unitFor($this->organization_id, $key) : null;
        }
    }

    /** The platform owner belongs to no organization. */
    protected function requiresOrganization(): bool
    {
        return $this->role !== UserRole::Owner;
    }

    public function isOwner(): bool
    {
        return $this->role === UserRole::Owner;
    }

    /**
     * Signed up on their own and hasn't confirmed their email yet. Accounts
     * someone else made confirm theirs by signing in with the temporary
     * password emailed to them and replacing it (AuthController::changePassword),
     * so they're never asked twice.
     */
    public function needsEmailVerification(): bool
    {
        return $this->email_verified_at === null && ! $this->must_change_password;
    }

    public function facility(): BelongsTo
    {
        return $this->belongsTo(Facility::class);
    }

    /** The organization's role (permissions, scope); null for the platform owner. */
    public function roleModel(): BelongsTo
    {
        // Always the account's own organization's, whichever Tenant is set (e.g. /auth/me runs outside one).
        return $this->belongsTo(Role::class, 'role_id')->withoutGlobalScope(Role::ORGANIZATION_SCOPE);
    }

    /** The unit a unit-scoped role works in (it and everything below it). */
    public function orgUnit(): BelongsTo
    {
        return $this->belongsTo(OrgUnit::class)->withoutGlobalScope(OrgUnit::ORGANIZATION_SCOPE);
    }

    public function lga(): BelongsTo
    {
        return $this->belongsTo(Lga::class);
    }

    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class);
    }
}
