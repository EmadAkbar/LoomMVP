<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class SyncAssignedMembersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // super admin only, enforced in AdminUserService
    }

    public function rules(): array
    {
        return [
            // The full list: members not in it are unassigned. [] removes all.
            'member_ids' => ['present', 'array', 'max:1000'],
            'member_ids.*' => ['integer', 'distinct', 'exists:users,id'],
        ];
    }
}
