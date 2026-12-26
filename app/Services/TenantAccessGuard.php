<?php

namespace App\Services;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Validation\ValidationException;

final class TenantAccessGuard
{
    /** Permissions an active member needs to be able to restore everyone's access. */
    private const ADMINISTRATOR_PERMISSIONS = ['users.manage', 'roles.manage'];

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $context,
    ) {}

    /** @param array<int, string> $permissionKeys */
    public function assertCanGrant(User $actor, array $permissionKeys): void
    {
        foreach (array_unique($permissionKeys) as $key) {
            if (! $actor->hasPermission($key)) {
                throw new AuthorizationException('You cannot grant permissions that you do not have.');
            }
        }
    }

    public function assertCanAssign(User $actor, Role $role): void
    {
        $this->assertCanGrant($actor, $role->permissions()->pluck('key')->all());
    }

    /**
     * Runs the change and rolls it back if it leaves the tenant without administrators.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    public function preservingAdministrators(callable $change): mixed
    {
        return $this->database->transaction(function () use ($change): mixed {
            Tenant::query()->whereKey($this->context->requireId())->lockForUpdate()->first();
            $hadAdministrator = $this->hasAdministrator();
            $result = $change();
            if ($hadAdministrator && ! $this->hasAdministrator()) {
                throw ValidationException::withMessages([
                    'role_id' => 'The tenant must keep at least one active administrator.',
                ]);
            }

            return $result;
        });
    }

    private function hasAdministrator(): bool
    {
        $query = TenantUser::query()
            ->where('tenant_id', $this->context->requireId())
            ->where('status', 'active');
        foreach (self::ADMINISTRATOR_PERMISSIONS as $permission) {
            $query->whereHas('role.permissions', fn ($permissions) => $permissions->where('key', $permission));
        }

        return $query->exists();
    }
}
