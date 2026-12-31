<?php

declare(strict_types=1);

namespace App\Http\Requests\Dashboard;

use App\Enums\MerchantRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ChangeMerchantMemberRoleRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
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

    public function role(): MerchantRole
    {
        return MerchantRole::from((string) $this->validated('role'));
    }
}
