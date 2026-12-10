<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\AdminScope;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AssignRoleRequest;
use App\Http\Requests\Admin\CreateUserRequest;
use App\Http\Requests\Admin\SetAdminScopeRequest;
use App\Http\Requests\Admin\SyncAssignedMembersRequest;
use App\Http\Requests\Admin\ListUsersRequest;
use App\Http\Requests\Admin\ListVideosRequest;
use App\Http\Requests\Admin\SuspendUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Http\Resources\Admin\AdminUserResource;
use App\Http\Resources\Admin\AdminVideoResource;
use App\Models\User;
use App\Services\Admin\AdminUserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

class AdminUserController extends Controller
{
    public function __construct(private readonly AdminUserService $service) {}

    /** GET /admin/users — the admin console users table. */
    public function index(ListUsersRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $users = $this->service->paginate($request->user(), $filters);

        return $this->ok('Users fetched successfully.', [
            'counts' => $this->service->tabCounts($request->user(), $filters),
            'users' => AdminUserResource::collection($users)->response()->getData(true),
        ]);
    }

    /** POST /admin/users — add a user; recorded as "added by" the signed-in admin. */
    public function store(CreateUserRequest $request): JsonResponse
    {
        $result = $this->service->createUser($request->user(), $request->validated());

        return response()->json([
            'success' => true,
            'message' => $result['password_email_sent']
                ? 'User created. An email to set their password has been sent.'
                : 'User created successfully.',
            'data' => [
                'user' => $this->row($result['user']),
                'password_email_sent' => $result['password_email_sent'],
            ],
            'errors' => null,
        ], 201);
    }

    /** GET /admin/users/{user} — profile, stats and recent videos of one user. */
    public function show(Request $request, User $user): JsonResponse
    {
        $this->service->ensureCanView($request->user(), $user);

        return $this->ok('User fetched successfully.', $this->detailsPayload($user, $request->user()));
    }

    /** POST /admin/users/{user}/verify-email — super admin marks the email verified. Idempotent. */
    public function verifyEmail(Request $request, User $user): JsonResponse
    {
        $changed = $this->service->verifyEmail($request->user(), $user);

        return $this->ok(
            $changed ? 'Email marked as verified.' : 'Email is already verified.',
            $this->detailsPayload($user->refresh(), $request->user()),
        );
    }

    /** DELETE /admin/users/{user}/verify-email — undo a verification. Idempotent. */
    public function unverifyEmail(Request $request, User $user): JsonResponse
    {
        $changed = $this->service->unverifyEmail($request->user(), $user);

        return $this->ok(
            $changed ? 'Email marked as unverified.' : 'Email is already unverified.',
            $this->detailsPayload($user->refresh(), $request->user()),
        );
    }

    /** The GET /admin/users/{user} response body. */
    private function detailsPayload(User $user, User $viewer): array
    {
        $details = $this->service->details($user, $viewer);

        return [
            'user' => new AdminUserResource($user),
            'account' => $details['account'],
            'management' => $details['management'],
            'stats' => $details['stats'],
            'recent_videos' => AdminVideoResource::collection($details['recent_videos']),
        ];
    }

    /** PUT /admin/users/{user}/scope — super admin sets an admin's access: all | assigned. */
    public function setScope(SetAdminScopeRequest $request, User $user): JsonResponse
    {
        $user = $this->service->setAdminScope(
            $request->user(),
            $user,
            AdminScope::from($request->string('admin_scope')->toString()),
        );

        return $this->ok('Admin access updated successfully.', ['user' => $this->row($user)]);
    }

    /** GET /admin/users/{user}/assigned-members — members an admin is responsible for. */
    public function assignedMembers(Request $request, User $user): JsonResponse
    {
        $this->service->ensureCanView($request->user(), $user);

        return $this->ok('Assigned members fetched successfully.', [
            'admin_scope' => $user->admin_scope?->value,
            'members' => AdminUserResource::collection($this->service->membersOfAdmin($user)),
        ]);
    }

    /** PUT /admin/users/{user}/assigned-members — super admin replaces an admin's assigned members. */
    public function syncAssignedMembers(SyncAssignedMembersRequest $request, User $user): JsonResponse
    {
        $user = $this->service->syncAssignedMembers($request->user(), $user, $request->input('member_ids', []));

        return $this->ok('Assigned members updated successfully.', [
            'admin_scope' => $user->admin_scope?->value,
            'members' => AdminUserResource::collection($this->service->membersOfAdmin($user)),
        ]);
    }

    /** GET /admin/users/{user}/videos — every video the user uploaded, paginated. */
    public function videos(ListVideosRequest $request, User $user): JsonResponse
    {
        $this->service->ensureCanView($request->user(), $user);

        $videos = $this->service->paginateVideos($request->user(), [...$request->validated(), 'user_id' => $user->id]);

        return $this->ok('User videos fetched successfully.', [
            'videos' => AdminVideoResource::collection($videos)->response()->getData(true),
        ]);
    }

    /** PATCH /admin/users/{user} — edit name / email. */
    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        $user = $this->service->update($request->user(), $user, $request->validated());

        return $this->ok('User updated successfully.', ['user' => $this->row($user)]);
    }

    /** PUT /admin/users/{user}/role */
    public function assignRole(AssignRoleRequest $request, User $user): JsonResponse
    {
        $user = $this->service->assignRole($request->user(), $user, UserRole::from($request->string('role')->toString()));

        return $this->ok('Role updated successfully.', ['user' => $this->row($user)]);
    }

    /** POST /admin/users/{user}/suspend */
    public function suspend(SuspendUserRequest $request, User $user): JsonResponse
    {
        $user = $this->service->suspend($request->user(), $user, $request->input('reason'));

        return $this->ok('User suspended successfully.', ['user' => $this->row($user)]);
    }

    /** POST /admin/users/{user}/activate */
    public function activate(Request $request, User $user): JsonResponse
    {
        $user = $this->service->activate($request->user(), $user);

        return $this->ok('User activated successfully.', ['user' => $this->row($user)]);
    }

    /** POST /admin/users/{user}/password-reset — emails the user a reset link. */
    public function sendPasswordReset(Request $request, User $user): JsonResponse
    {
        $this->service->ensureCanManage($request->user(), $user, allowSelf: true);

        try {
            $status = Password::sendResetLink(['email' => $user->email]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'We could not send the reset email right now. Please try again shortly.',
                'data' => null,
                'errors' => null,
            ], 503);
        }

        if ($status === Password::RESET_THROTTLED) {
            throw ValidationException::withMessages([
                'user' => ['A reset link was sent recently. Please wait a minute before trying again.'],
            ]);
        }

        return $this->ok("A password reset link has been sent to {$user->email}.", null);
    }

    /** DELETE /admin/users/{user}/sessions — log the user out of every device. */
    public function revokeSessions(Request $request, User $user): JsonResponse
    {
        $revoked = $this->service->revokeSessions($request->user(), $user);

        return $this->ok('All sessions revoked.', ['revoked' => $revoked]);
    }

    /** DELETE /admin/users/{user} — removes the account and all of its videos. */
    public function destroy(Request $request, User $user): JsonResponse
    {
        $this->service->delete($request->user(), $user);

        return $this->ok('User deleted successfully.', null);
    }

    private function row(User $user): AdminUserResource
    {
        return new AdminUserResource(
            $user->load(AdminUserService::rowRelations())->loadCount(['videos', 'videoViews'])->loadSum(AdminUserService::storageSum(), 'size_bytes')
        );
    }

    private function ok(string $message, mixed $data): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
            'errors' => null,
        ]);
    }
}
