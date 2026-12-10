<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\Permission as PermissionName;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Services\Admin\AdminUserService;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

class AdminDashboardController extends Controller
{
    public function __construct(private readonly AdminUserService $service) {}

    /** GET /admin/stats — platform-wide totals for the console header / overview. */
    public function stats(\Illuminate\Http\Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Platform stats fetched successfully.',
            'data' => $this->service->platformStats($request->user()),
            'errors' => null,
        ]);
    }

    /** GET /admin/roles — roles with their permissions, for the role picker. */
    public function roles(): JsonResponse
    {
        $userCounts = DB::table(config('permission.table_names.model_has_roles'))
            ->where('model_type', (new User)->getMorphClass())
            ->select('role_id', DB::raw('count(*) as total'))
            ->groupBy('role_id')
            ->pluck('total', 'role_id');

        $roles = Role::query()->with('permissions:id,name')->get()
            ->sortBy(fn (Role $r) => array_search($r->name, UserRole::values(), true))
            ->values()
            ->map(fn (Role $r) => [
                'name' => $r->name,
                'label' => UserRole::tryFrom($r->name)?->label() ?? $r->name,
                'users_count' => (int) ($userCounts[$r->id] ?? 0),
                'permissions' => $r->name === UserRole::SuperAdmin->value
                    ? PermissionName::values()
                    : $r->permissions->pluck('name')->values(),
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Roles fetched successfully.',
            'data' => ['roles' => $roles],
            'errors' => null,
        ]);
    }
}
