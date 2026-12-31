<?php

declare(strict_types=1);

namespace App\Http\Requests\Dashboard;

use Illuminate\Foundation\Http\FormRequest;

class MerchantListRequest extends FormRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'starting_after' => ['sometimes', 'required', 'string', 'prohibits:ending_before'],
            'ending_before' => ['sometimes', 'required', 'string', 'prohibits:starting_after'],
        ];
    }

    public function limit(): int
    {
        return (int) ($this->validated('limit') ?? 20);
    }

    public function startingAfter(): ?string
    {
        $value = $this->validated('starting_after');

        return is_string($value) ? $value : null;
    }

    public function endingBefore(): ?string
    {
        $value = $this->validated('ending_before');

        return is_string($value) ? $value : null;
    }
}
