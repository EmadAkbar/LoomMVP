<?php

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListUsersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route is guarded by `can:users.view`
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            // a single role, or the "admins" / "members" tab groups
            'role' => ['nullable', Rule::in([...UserRole::values(), 'admins', 'members'])],
            'status' => ['nullable', Rule::enum(UserStatus::class)],
            'added_by' => ['nullable', Rule::in(['self', 'admin', 'super_admin'])],
            'sort' => ['nullable', Rule::in(['name', 'email', 'registered_at', 'last_active_at', 'last_login_at', 'videos_count', 'total_views'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
