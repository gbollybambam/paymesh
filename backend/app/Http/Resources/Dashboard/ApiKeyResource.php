<?php

declare(strict_types=1);

namespace App\Http\Resources\Dashboard;

use App\Models\ApiKey;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ApiKey
 */
class ApiKeyResource extends JsonResource
{
    public function __construct(ApiKey $resource, private readonly ?string $secret = null)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->public_id,
            'object' => 'api_key',
            'created' => $this->created_at?->timestamp,
            'livemode' => $this->livemode,
            'name' => $this->name,
            'key_type' => $this->key_type,
            'key_prefix' => $this->lookup_prefix,
            'last4' => $this->last_four,
            'scopes' => $this->scopes,
            'last_used_at' => $this->last_used_at?->timestamp,
            'expires_at' => $this->expires_at?->timestamp,
            'revoked_at' => $this->revoked_at?->timestamp,
        ];

        if ($this->secret !== null) {
            $data['secret'] = $this->secret;
        }

        return $data;
    }
}
