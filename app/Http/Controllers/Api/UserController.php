<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateMemberRoleRequest;
use App\Models\Role;
use App\Models\TenantUser;
use App\Services\TenantAccessGuard;
use App\Support\ApiResponse;
use App\Support\AuditService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;

class UserController extends Controller
{
    public function __construct(private readonly AuditService $audit, private readonly TenantAccessGuard $access) {}

    public function index(): JsonResponse
    {
        abort_unless(request()->user()->hasPermission('users.manage'), 403, 'You do not have permission to manage users.');
        $users = TenantUser::query()->with(['user:id,name,email', 'role:id,name'])->where('tenant_id', app(TenantContext::class)->requireId())->paginate(ApiResponse::perPage(request('per_page', 25)));

        return ApiResponse::paginated($users);
    }

    public function updateRole(UpdateMemberRoleRequest $request, int $userId): JsonResponse
    {
        abort_unless($request->user()->hasPermission('users.manage'), 403, 'You do not have permission to manage users.');
        $membership = TenantUser::query()->where('tenant_id', app(TenantContext::class)->requireId())->where('user_id', $userId)->firstOrFail();
        $role = Role::query()
            ->where('tenant_id', app(TenantContext::class)->requireId())
            ->findOrFail($request->integer('role_id'));
        $old = $membership->getAttributes();
        $status = $request->input('status', $membership->status);
        if ((int) $membership->role_id !== (int) $role->id || ($status === 'active' && $membership->status !== 'active')) {
            $this->access->assertCanAssign($request->user(), $role);
        }
        $this->access->preservingAdministrators(fn () => $membership->update(['role_id' => $role->id, 'status' => $status]));
        $this->audit->record('permission_change', 'TenantUser', $membership->id, oldValues: $old, newValues: $membership->getAttributes());

        return ApiResponse::success($membership->fresh()->load(['user:id,name,email', 'role:id,name']));
    }
}
