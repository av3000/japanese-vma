<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Application\Auth\DTOs\AuthenticatedUser;
use App\Application\Auth\Interfaces\Providers\CurrentUserProviderInterface;
use App\Application\Catalogues\Services\CatalogueServiceInterface;
use App\Application\JapaneseMaterial\Services\DictionaryItemLookupServiceInterface;
use App\Domain\Catalogues\Models\Catalogue;
use App\Domain\JapaneseMaterial\DTOs\DictionaryItemReference;
use App\Domain\Shared\Enums\SavedListType;
use App\Domain\Shared\ValueObjects\EntityId;
use App\Domain\Study\ValueObjects\FlashcardQuestion;
use App\Mcp\Support\DeckKind;
use App\Mcp\Support\ToolFailure;
use App\Shared\Results\Result;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * What `add_to_list` and `remove_from_list` share: both take a list uuid and a dictionary item uuid,
 * answer for the signed-in learner only, and describe the outcome in uuids and words, never in the
 * integer ids the website's services use.
 *
 * The service's own failure messages name integer item ids, so none of them is passed on: each
 * failure code is mapped to a message written here.
 *
 * `handle` answers a missing list, a list private to someone else and a list public to someone else with
 * the same message, and does so before it looks at the list's kind or the item's kind, so the answer says
 * nothing about which lists exist. A learner is always present: the route's guard has already refused
 * anyone else, and answering as if they had no lists would hide a wiring mistake.
 */
abstract class ChangesMyListTool extends Tool
{
    /** One answer for a missing list, another learner's list and a list the learner may only read. */
    protected const NOT_YOUR_LIST = 'No list of yours with that id. Use my_lists to get one.';

    private const NO_SUCH_ITEM = 'No kanji, word or radical with that item id. Get one from lookup_word, lookup_kanji or get_flashcards.';

    private const UNSUPPORTED_LIST = 'Only lists of kanji, words or radicals can be changed here.';

    private const TRY_LATER = 'The list could not be changed right now. Try again later.';

    /**
     * @return list<string> The two outcomes: the first is the change made, the second is "nothing to do".
     */
    abstract protected function statuses(): array;

    /**
     * Applies the change for the list's owner.
     */
    abstract protected function apply(
        CatalogueServiceInterface $catalogues,
        EntityId $list,
        int $itemId,
        AuthenticatedUser $learner,
    ): Result;

    /**
     * The error code that means "the item was already (or is already not) there".
     */
    abstract protected function nothingToDoCode(): string;

    /**
     * @return string A sentence saying what happened, for the learner.
     */
    abstract protected function sentence(string $status, string $listTitle, string $itemLabel): string;

    public function handle(
        Request $request,
        CatalogueServiceInterface $catalogues,
        DictionaryItemLookupServiceInterface $dictionary,
        CurrentUserProviderInterface $currentUser,
    ): Response|ResponseFactory {
        try {
            $input = $request->validate($this->rules(), $this->messages());
        } catch (ValidationException $exception) {
            return ToolFailure::fromValidation($exception);
        }

        $learner = $currentUser->currentAuthenticatedUser();

        if ($learner === null) {
            return Response::error('Sign in to change your lists.');
        }

        $item = $dictionary->findByUuid(new EntityId($input['item']));

        if ($item === null) {
            return Response::error(self::NO_SUCH_ITEM);
        }

        $listUuid = new EntityId($input['list']);
        $viewable = $catalogues->getViewableCatalogue($listUuid, $learner);

        if ($viewable->isFailure()) {
            return $this->failureOf($viewable);
        }

        /** @var Catalogue $catalogue */
        $catalogue = $viewable->getData();

        if (! $learner->id->equals($catalogue->getOwnerId())) {
            return Response::error(self::NOT_YOUR_LIST);
        }

        $held = FlashcardQuestion::baseType($catalogue->getType());

        if ($held === null || DeckKind::fromListType($held) === null) {
            return Response::error(self::UNSUPPORTED_LIST);
        }

        if ($held !== $item->family) {
            return Response::error($this->mismatchMessage($held, $item));
        }

        $result = $this->apply($catalogues, $listUuid, $item->id, $learner);
        $status = $this->statuses()[0];

        if ($result->isFailure()) {
            if ($result->getError()->code !== $this->nothingToDoCode()) {
                return $this->failureOf($result);
            }

            $status = $this->statuses()[1];
        }

        $title = (string) $catalogue->getTitle();

        return Response::structured([
            'status' => $status,
            'list' => ['uuid' => $catalogue->getUid()->value(), 'title' => $title],
            'item' => [
                'uuid' => $input['item'],
                'label' => $item->label,
                'kind' => DeckKind::fromListType($item->family)?->value,
            ],
            'message' => $this->sentence($status, $title, $item->label),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'list' => $schema->string()
                ->description("The uuid of one of the learner's own lists, from my_lists.")
                ->required(),
            'item' => $schema->string()
                ->description('The uuid of the kanji, word or radical, from lookup_word, lookup_kanji or get_flashcards. It must be the same kind as the list.')
                ->required(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum($this->statuses())->description($this->statusDescription())->required(),
            'list' => $schema->object([
                'uuid' => $schema->string()->required(),
                'title' => $schema->string()->required(),
            ])->required(),
            'item' => $schema->object([
                'uuid' => $schema->string()->required(),
                'label' => $schema->string()->description('The word as written, the kanji character or the radical.')->required(),
                'kind' => $schema->string()->enum(DeckKind::names())->required(),
            ])->required(),
            'message' => $schema->string()->description('A sentence to tell the learner what happened.')->required(),
        ];
    }

    abstract protected function statusDescription(): string;

    private function failureOf(Result $failure): Response
    {
        return match ($failure->getError()->code) {
            'Catalogues.NotFound', 'Catalogues.AccessDenied' => Response::error(self::NOT_YOUR_LIST),
            'Catalogues.InvalidItemForType' => Response::error(self::NO_SUCH_ITEM),
            default => Response::error(self::TRY_LATER),
        };
    }

    private function mismatchMessage(SavedListType $held, DictionaryItemReference $item): string
    {
        $listKind = DeckKind::fromListType($held)?->value;
        $itemKind = DeckKind::fromListType($item->family)?->value;

        return "This list holds {$listKind} but the item is of kind {$itemKind}. Pass an item of the list's kind.";
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(): array
    {
        return [
            'list' => ['bail', 'required', 'string', 'uuid'],
            'item' => ['bail', 'required', 'string', 'uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        return [
            'list.required' => 'is required: the uuid of a list from my_lists.',
            'list.string' => 'must be the uuid of a list from my_lists.',
            'list.uuid' => 'must be the uuid of a list from my_lists.',
            'item.required' => 'is required: the uuid of a kanji, word or radical.',
            'item.string' => 'must be the uuid of a kanji, word or radical.',
            'item.uuid' => 'must be the uuid of a kanji, word or radical.',
        ];
    }
}
