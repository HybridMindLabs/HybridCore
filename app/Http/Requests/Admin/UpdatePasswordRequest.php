<?php

namespace App\Http\Requests\Admin;

use App\Services\Auth\LoginSecurityService;
use Illuminate\Foundation\Http\FormRequest;

class UpdatePasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(LoginSecurityService $security): array
    {
        return [
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', $security->passwordRules()],
        ];
    }
}
