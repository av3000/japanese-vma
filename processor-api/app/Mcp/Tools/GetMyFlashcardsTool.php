<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Application\Auth\DTOs\AuthenticatedUser;
use App\Application\Auth\Interfaces\Providers\CurrentUserProviderInterface;
use App\Mcp\Presenters\FlashcardPresenter;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * `get_flashcards` on the signed-in server: the same tool, name and inputs, the same output but for an item uuid on each card, and the cards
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

        $replaced = preg_replace(
            '/^Get a set of flashcards from a public study list, by the uuid find_decks gave, to quiz the learner with\./',
            "Get a set of flashcards from a study list, by the uuid find_decks or my_lists gave, to quiz the learner with. The learner's own private lists work too.",
            $text,
        ) ?? $text;

        return $replaced."\nEach card here also has item, the uuid of its kanji, word or radical, to name the card when the quiz is saved with record_study_session.";
    }

    protected function viewer(): ?AuthenticatedUser
    {
        return $this->currentUser->currentAuthenticatedUser();
    }

    /**
     * An answer saved with record_study_session names its card by this uuid.
     */
    protected function cardsNameTheirItems(): bool
    {
        return true;
    }

    protected function extraCardProperties(JsonSchema $schema): array
    {
        return [
            'item' => $schema->string()->description('The uuid of this card\'s kanji, word or radical. Pass it as item when saving the quiz with record_study_session.')->required(),
        ];
    }
}
