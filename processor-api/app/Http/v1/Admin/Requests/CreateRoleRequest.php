<?php

declare(strict_types=1);

namespace App\Http\v1\Admin\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Roles are only checked against the session and Passport guards, not Sanctum's own.
        $roleGuards = ['web', 'api'];

        return [
            'name' => [
                'required',
                'string',
                'max:255',
            ],
            'guard_name' => [
                'nullable',
                'string',
                'max:255',
                Rule::in($roleGuards),
            ],
        ];
    }

    public function getName(): string
    {
        return $this->input('name');
    }

    public function getGuardName(): ?string
    {
        return $this->input('guard_name');
    }
}
