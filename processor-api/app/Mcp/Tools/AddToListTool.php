<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Application\Auth\DTOs\AuthenticatedUser;
use App\Application\Catalogues\Services\CatalogueServiceInterface;
use App\Domain\Shared\ValueObjects\EntityId;
use App\Shared\Results\Result;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('add_to_list')]
#[Title("Add a kanji, word or radical to one of the learner's lists")]
#[Description(<<<'TEXT'
Add one kanji, word or radical to one of the signed-in learner's own lists. This changes the learner's data.
list is the uuid of one of the learner's lists, from my_lists. item is the uuid of the kanji, word or radical, from lookup_word, lookup_kanji or get_flashcards, and it must be the same kind as the list: a kanji for a kanji list, a word for a words list, a radical for a radicals list.
Adding something that is already on the list changes nothing and answers status already_on_list, so it is safe to repeat. A new entry answers status added.
Only the learner's own lists can be changed. A list that is someone else's, public or private, answers like one that does not exist. Sentence, article, lyric and artist lists cannot be changed here.
Ask the learner before adding, unless they asked for it.
TEXT)]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class AddToListTool extends ChangesMyListTool
{
    protected function statuses(): array
    {
        return ['added', 'already_on_list'];
    }

    protected function statusDescription(): string
    {
        return 'added when the item is now on the list because of this call; already_on_list when it was there before and nothing changed.';
    }

    protected function nothingToDoCode(): string
    {
        return 'Catalogues.DuplicateItem';
    }

    protected function apply(CatalogueServiceInterface $catalogues, EntityId $list, int $itemId, AuthenticatedUser $learner): Result
    {
        return $catalogues->addItemToCatalogue($list, $itemId, $learner);
    }

    protected function sentence(string $status, string $listTitle, string $itemLabel): string
    {
        return $status === 'added'
            ? "Added {$itemLabel} to {$listTitle}."
            : "{$itemLabel} is already on {$listTitle}; nothing changed.";
    }
}
