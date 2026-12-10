<?php

namespace App\Http\Requests\Admin;

use App\Enums\AdminScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SetAdminScopeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // super admin only, enforced in AdminUserService
    }

    public function rules(): array
    {
        return [
            'admin_scope' => ['required', Rule::enum(AdminScope::class)],
        ];
    }
}
