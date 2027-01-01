<?php

declare(strict_types=1);

namespace App\Http\Requests\Dashboard;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateApiKeyRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);

        $scopes = $this->input('scopes');
        if (is_array($scopes) && array_is_list($scopes)) {
            sort($scopes, SORT_STRING);
            $this->merge(['scopes' => $scopes]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string'],
            'livemode' => ['required', 'boolean'],
            'key_type' => ['required', 'string', Rule::in(['secret', 'restricted'])],
            'scopes' => [
                'required_if:key_type,restricted',
                'array',
                'min:1',
                'prohibited_if:key_type,secret',
            ],
            'scopes.*' => ['string', 'distinct', Rule::in(['payments:read', 'payments:write'])],
            'idempotency_key' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array{name: string, livemode: bool, key_type: string, scopes: list<string>}
     */
    public function payload(): array
    {
        $keyType = (string) $this->validated('key_type');
        $scopes = $keyType === 'secret'
            ? ['*']
            : array_values((array) $this->validated('scopes'));

        return [
            'name' => (string) $this->validated('name'),
            'livemode' => (bool) $this->validated('livemode'),
            'key_type' => $keyType,
            'scopes' => $scopes,
        ];
    }

    public function idempotencyKey(): string
    {
        return (string) $this->validated('idempotency_key');
    }
}
