<?php

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AssignRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route is guarded by `can:users.assign-role`
    }

    public function rules(): array
    {
        return [
            // super_admin is reserved for the SUPER_ADMIN_EMAIL account (SuperAdminSeeder).
            'role' => ['required', Rule::in([UserRole::Admin->value, UserRole::Member->value])],
        ];
    }
}
