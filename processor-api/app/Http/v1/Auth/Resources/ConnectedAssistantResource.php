<?php

declare(strict_types=1);

namespace App\Http\v1\Auth\Resources;

use App\Domain\Auth\DTOs\ConnectedAssistant;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property ConnectedAssistant $resource
 */
class ConnectedAssistantResource extends JsonResource
{
    /**
     * @return array{uuid: string, name: string, redirect_uri: string, connected_at: string, last_renewed_at: string}
     */
    public function toArray($request): array
    {
        /** @var ConnectedAssistant $assistant */
        $assistant = $this->resource;

        return [
            'uuid' => $assistant->uuid->value(),
            'name' => $assistant->name,
            'redirect_uri' => $assistant->redirectUri,
            'connected_at' => $assistant->connectedAt->format('c'),
            'last_renewed_at' => $assistant->lastRenewedAt->format('c'),
        ];
    }
}
