<?php

declare(strict_types=1);

namespace App\Http\Requests\Dashboard;

use Illuminate\Foundation\Http\FormRequest;

class TransferMerchantOwnershipRequest extends FormRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['required', 'string', 'exists:users,public_id'],
        ];
    }

    public function targetPublicId(): string
    {
        return (string) $this->validated('user_id');
    }
}
