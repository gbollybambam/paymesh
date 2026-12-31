<?php

declare(strict_types=1);

namespace App\Http\Resources\Dashboard;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class MerchantMemberResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->public_id,
            'object' => 'user',
            'created' => $this->created_at?->timestamp,
            'livemode' => false,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->getAttribute('membership_role'),
        ];
    }
}
