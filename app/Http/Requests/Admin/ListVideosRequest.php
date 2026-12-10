<?php

namespace App\Http\Requests\Admin;

use App\Enums\VideoPrivacy;
use App\Enums\VideoStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListVideosRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route is guarded by `can:videos.view`
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::enum(VideoStatus::class)],
            'privacy' => ['nullable', Rule::enum(VideoPrivacy::class)],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'include_deleted' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
