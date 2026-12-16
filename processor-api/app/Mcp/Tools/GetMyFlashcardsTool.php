<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Application\Auth\DTOs\AuthenticatedUser;
use App\Application\Auth\Interfaces\Providers\CurrentUserProviderInterface;
use App\Mcp\Presenters\FlashcardPresenter;

/**
 * `get_flashcards` on the signed-in server: the same tool, name, inputs and output, and the cards
 * can also come from the learner's own private lists.
 *
 * The learner is the viewer, so the deck service applies the rule it applies on the website:
 * a private list is visible to its owner. An assistant is never staff (the `mcp` guard drops the
 * admin flag), so another learner's private list answers like one that does not exist.
 */
class GetMyFlashcardsTool extends GetFlashcardsTool
{
    protected const NOT_FOUND_MESSAGE = 'No list with that id. Use find_decks or my_lists to get one.';

    public function __construct(
        FlashcardPresenter $presenter,
        private readonly CurrentUserProviderInterface $currentUser,
    ) {
        parent::__construct($presenter);
    }

    public function description(): string
    {
        $text = parent::description();

        return preg_replace(
            '/^Get a set of flashcards from a public study list, by the uuid find_decks gave, to quiz the learner with\./',
            "Get a set of flashcards from a study list, by the uuid find_decks or my_lists gave, to quiz the learner with. The learner's own private lists work too.",
            $text,
        ) ?? $text;
    }

    protected function viewer(): ?AuthenticatedUser
    {
        return $this->currentUser->currentAuthenticatedUser();
    }
}
