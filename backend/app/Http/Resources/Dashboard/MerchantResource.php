<?php

declare(strict_types=1);

namespace App\Http\Resources\Dashboard;

use App\Models\Merchant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Merchant
 */
class MerchantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->public_id,
            'object' => 'merchant',
            'created' => $this->created_at?->timestamp,
            'livemode' => false,
            'name' => $this->name,
            'role' => $this->getAttribute('membership_role'),
        ];
    }
}
