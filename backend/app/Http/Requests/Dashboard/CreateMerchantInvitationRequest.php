<?php

declare(strict_types=1);

namespace App\Http\Requests\Dashboard;

use App\Enums\MerchantRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateMerchantInvitationRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => mb_strtolower(trim($email))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:255'],
            'role' => [
                'required',
                'string',
                Rule::in([
                    MerchantRole::Admin->value,
                    MerchantRole::Developer->value,
                    MerchantRole::Viewer->value,
                ]),
            ],
        ];
    }

    public function normalizedEmail(): string
    {
        return (string) $this->validated('email');
    }

    public function role(): MerchantRole
    {
        return MerchantRole::from((string) $this->validated('role'));
    }
}
