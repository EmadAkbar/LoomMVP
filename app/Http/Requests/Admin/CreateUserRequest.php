<?php

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route is guarded by `can:users.create`
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            // Optional: when omitted the user is emailed a link to set their own password.
            'password' => ['nullable', 'string', 'min:8'],
            // super_admin cannot be created; "admin" is allowed for the super admin only.
            'role' => ['nullable', Rule::in([UserRole::Admin->value, UserRole::Member->value])],
        ];
    }
}
