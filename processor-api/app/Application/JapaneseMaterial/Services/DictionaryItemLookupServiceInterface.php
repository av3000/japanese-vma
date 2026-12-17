<?php

declare(strict_types=1);

namespace App\Application\JapaneseMaterial\Services;

use App\Domain\JapaneseMaterial\DTOs\DictionaryItemReference;
use App\Domain\Shared\ValueObjects\EntityId;

/**
 * Finds a kanji, word or radical by the uuid the public tools and endpoints hand out, for callers
 * that must pass its id to a service that still takes integer ids (the list services).
 */
interface DictionaryItemLookupServiceInterface
{
    /**
     * Null when no kanji, word or radical has this uuid.
     */
    public function findByUuid(EntityId $uuid): ?DictionaryItemReference;
}
