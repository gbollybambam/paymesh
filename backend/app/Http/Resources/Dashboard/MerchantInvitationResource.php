<?php

declare(strict_types=1);

namespace App\Http\Resources\Dashboard;

use App\Models\MerchantInvitation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MerchantInvitation
 */
class MerchantInvitationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->public_id,
            'object' => 'merchant_invitation',
            'created' => $this->created_at?->timestamp,
            'livemode' => false,
            'email' => $this->email,
            'role' => $this->role->value,
            'expires_at' => $this->expires_at->toIso8601String(),
            'accepted_at' => $this->accepted_at?->toIso8601String(),
        ];
    }
}
