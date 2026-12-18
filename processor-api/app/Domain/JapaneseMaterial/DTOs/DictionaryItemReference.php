<?php

declare(strict_types=1);

namespace App\Domain\JapaneseMaterial\DTOs;

use App\Domain\Shared\Enums\SavedListType;

/**
 * One dictionary item found by its public uuid: which kind of item it is, the id the list services
 * take, and the text a person knows it by (the word, the kanji or the radical itself).
 */
final readonly class DictionaryItemReference
{
    /**
     * @param SavedListType $family KANJIS, WORDS or RADICALS
     */
    public function __construct(
        public SavedListType $family,
        public int $id,
        public string $label,
    ) {
    }
}
