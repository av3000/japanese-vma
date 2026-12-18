<?php

declare(strict_types=1);

namespace App\Application\JapaneseMaterial\Services;

use App\Application\JapaneseMaterial\Kanjis\Interfaces\Repositories\KanjiRepositoryInterface;
use App\Application\JapaneseMaterial\Radicals\Interfaces\Repositories\RadicalRepositoryInterface;
use App\Application\JapaneseMaterial\Words\Interfaces\Repositories\WordRepositoryInterface;
use App\Domain\JapaneseMaterial\DTOs\DictionaryItemReference;
use App\Domain\Shared\Enums\SavedListType;
use App\Domain\Shared\ValueObjects\EntityId;

final class DictionaryItemLookupService implements DictionaryItemLookupServiceInterface
{
    public function __construct(
        private readonly KanjiRepositoryInterface $kanjis,
        private readonly WordRepositoryInterface $words,
        private readonly RadicalRepositoryInterface $radicals,
    ) {
    }

    public function findByUuid(EntityId $uuid): ?DictionaryItemReference
    {
        if ($word = $this->words->findByUuid($uuid)) {
            return new DictionaryItemReference(SavedListType::WORDS, $word->getIdValue(), $word->getSurface());
        }

        if ($kanji = $this->kanjis->findByUuid($uuid)) {
            return new DictionaryItemReference(SavedListType::KANJIS, $kanji->getIdValue(), $kanji->getCharacter()->value());
        }

        if ($radical = $this->radicals->findByUuid($uuid)) {
            return new DictionaryItemReference(SavedListType::RADICALS, $radical->getIdValue(), (string) $radical->getRadical());
        }

        return null;
    }
}
