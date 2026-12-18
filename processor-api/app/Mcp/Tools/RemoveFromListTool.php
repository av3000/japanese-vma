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

/**
 * Marked destructive because it deletes the learner's entry from the list, and a client that
 * asks before destructive tools should ask here. The entry can be added again, but nothing
 * else about it (such as its position in the list) is kept.
 */
#[Name('remove_from_list')]
#[Title("Remove a kanji, word or radical from one of the learner's lists")]
#[Description(<<<'TEXT'
Remove one kanji, word or radical from one of the signed-in learner's own lists. This deletes the entry from the learner's list.
list is the uuid of one of the learner's lists, from my_lists. item is the uuid of the kanji, word or radical, and it must be the same kind as the list.
Removing something that is not on the list changes nothing and answers status not_on_list, so it is safe to repeat. A removed entry answers status removed.
Only the learner's own lists can be changed. A list that is someone else's, public or private, answers like one that does not exist. Sentence, article, lyric and artist lists cannot be changed here.
Ask the learner before removing, unless they asked for it.
TEXT)]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
class RemoveFromListTool extends ChangesMyListTool
{
    protected function statuses(): array
    {
        return ['removed', 'not_on_list'];
    }

    protected function statusDescription(): string
    {
        return 'removed when the item was on the list and this call took it off; not_on_list when it was not there and nothing changed.';
    }

    protected function nothingToDoCode(): string
    {
        return 'Catalogues.ItemNotFound';
    }

    protected function apply(CatalogueServiceInterface $catalogues, EntityId $list, int $itemId, AuthenticatedUser $learner): Result
    {
        return $catalogues->removeItemFromCatalogue($list, $itemId, $learner);
    }

    protected function sentence(string $status, string $listTitle, string $itemLabel): string
    {
        return $status === 'removed'
            ? "Removed {$itemLabel} from {$listTitle}."
            : "{$itemLabel} was not on {$listTitle}; nothing changed.";
    }
}
