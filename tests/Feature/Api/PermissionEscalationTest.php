<?php

use App\Models\Permission;
use App\Models\Role;
use App\Models\TenantInvitation;
use App\Models\TenantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->actor = function (array ...$permissions) {
        $this->client = $this->createTenantUser(...$permissions);

        return $this->withToken($this->client['token'])
            ->withHeader('X-Tenant-ID', (string) $this->client['tenant']->id);
    };
    $this->role = function (array $keys): Role {
        $role = Role::create(['tenant_id' => $this->client['tenant']->id, 'name' => 'Role '.uniqid()]);
        $role->permissions()->sync(Permission::query()->whereIn('key', $keys)->pluck('id'));

        return $role;
    };
    $this->member = function (Role $role): User {
        $user = User::factory()->create();
        TenantUser::create([
            'tenant_id' => $this->client['tenant']->id, 'user_id' => $user->id,
            'role_id' => $role->id, 'status' => 'active',
        ]);

        return $user;
    };
});

it('only lets a role manager grant permissions they hold', function (): void {
    $api = ($this->actor)(['roles.manage', 'contacts.view']);

    $api->postJson('/api/v1/roles', ['name' => 'Powerful', 'permission_keys' => ['contacts.view', 'settings.manage']])
        ->assertForbidden();
    expect(Role::query()->where('name', 'Powerful')->exists())->toBeFalse();
    $api->postJson('/api/v1/roles', ['name' => 'Viewer', 'permission_keys' => ['contacts.view']])->assertCreated();
});

it('does not let a role manager add permissions they lack to an existing role', function (): void {
    $api = ($this->actor)(['roles.manage']);
    $role = ($this->role)(['audit.view']);

    $api->patchJson('/api/v1/roles/'.$role->id, ['name' => 'X', 'permission_keys' => ['audit.view', 'settings.manage']])
        ->assertForbidden();
    $api->patchJson('/api/v1/roles/'.$role->id, ['name' => 'Renamed', 'permission_keys' => ['audit.view']])
        ->assertOk()->assertJsonPath('data.name', 'Renamed');
});

it('does not let a user manager assign or invite to a more powerful role', function (): void {
    Notification::fake();
    $api = ($this->actor)(['users.manage', 'contacts.view']);
    $powerful = ($this->role)(['settings.manage']);
    $viewer = ($this->role)(['contacts.view']);
    $member = ($this->member)($viewer);

    $api->patchJson('/api/v1/users/'.$member->id.'/role', ['role_id' => $powerful->id])->assertForbidden();
    $api->postJson('/api/v1/users/invitations', ['email' => 'new@example.com', 'role_id' => $powerful->id])->assertForbidden();
    expect(TenantInvitation::withoutGlobalScopes()->count())->toBe(0);

    $api->patchJson('/api/v1/users/'.$member->id.'/role', ['role_id' => $viewer->id])->assertOk();
    $api->postJson('/api/v1/users/invitations', ['email' => 'new@example.com', 'role_id' => $viewer->id])->assertCreated();
});

it('keeps at least one active administrator', function (): void {
    $api = ($this->actor)();
    $self = $this->client['user'];
    $adminRole = TenantUser::query()->where('user_id', $self->id)->sole()->role;
    $viewer = ($this->role)(['contacts.view']);

    $api->patchJson('/api/v1/users/'.$self->id.'/role', ['role_id' => $viewer->id])->assertUnprocessable();
    $api->patchJson('/api/v1/users/'.$self->id.'/role', ['role_id' => $adminRole->id, 'status' => 'suspended'])->assertUnprocessable();
    $api->patchJson('/api/v1/roles/'.$adminRole->id, ['name' => 'Weak', 'permission_keys' => ['contacts.view']])->assertUnprocessable();
    $api->deleteJson('/api/v1/roles/'.$adminRole->id)->assertUnprocessable();
    expect($self->memberships()->sole()->role_id)->toBe($adminRole->id)
        ->and($adminRole->fresh()->permissions()->where('key', 'users.manage')->exists())->toBeTrue();

    ($this->member)($adminRole);
    $api->patchJson('/api/v1/users/'.$self->id.'/role', ['role_id' => $viewer->id])->assertOk();
});
