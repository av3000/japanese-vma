<?php

declare(strict_types=1);

namespace App\Http\v1\Auth\Resources;

use App\Domain\Users\Models\User as DomainUser;
use App\Http\v1\Admin\Resources\RoleResource;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property DomainUser $resource
 */
class AuthUserResource extends JsonResource
{
    public function toArray($request): array
    {
        /** @var DomainUser $user */
        $user = $this->resource;

        return [
            'id' => $user->getId()->value(),
            'uuid' => $user->getUuid()->value(),
            'name' => $user->getName()->value(),
            'email' => $user->getEmail()->value(),
            'roles' => RoleResource::collection($user->getRoles()),
            'is_admin' => $user->isAdmin(),
            'created_at' => $user->getCreatedAt()->format('c'),
        ];
    }
}
