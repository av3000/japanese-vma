<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Application\Auth\Interfaces\Providers\CurrentUserProviderInterface;
use App\Application\Catalogues\Services\CatalogueServiceInterface;
use App\Domain\Catalogues\DTOs\CatalogueListDTO;
use App\Domain\Catalogues\DTOs\CatalogueListItemDTO;
use App\Domain\Catalogues\DTOs\CatalogueListResultDTO;
use App\Domain\Shared\Enums\PublicityStatus;
use App\Mcp\Support\DeckKind;
use App\Mcp\Support\ToolFailure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('my_lists')]
#[Title("Get the learner's own study lists")]
#[Description(<<<'TEXT'
Get the signed-in learner's own study lists (decks) of kanji, words or radicals, newest first. Private lists are included.
kind is required and one kind per call: kanji, words or radicals. Sentence, article, lyric and artist lists are not offered.
Each result has uuid, title, description (null when the list has none), kind, items_count (the number of entries in the list) and is_public. The list's entries are not returned here: pass the uuid to get_flashcards to quiz the learner from it.
Only the learner's own lists are returned. Another learner's lists cannot be asked for, and find_decks finds public lists of everyone.
TEXT)]
#[IsReadOnly]
class MyListsTool extends Tool
{
    private const DEFAULT_LIMIT = 5;

    private const MAX_LIMIT = 20;

    /** The same cap as find_decks, so both tools page alike. */
    private const MAX_PAGE = 500;

    public function handle(
        Request $request,
        CatalogueServiceInterface $catalogues,
        CurrentUserProviderInterface $currentUser,
    ): Response|ResponseFactory {
        try {
            $input = $request->validate($this->rules(), $this->messages());
        } catch (ValidationException $exception) {
            return ToolFailure::fromValidation($exception);
        }

        $learner = $currentUser->currentAuthenticatedUser();

        // The route's guard has already refused anyone else. Answering like a learner with no lists would hide a wiring mistake.
        if ($learner === null) {
            return Response::error('Sign in to read your lists.');
        }

        $kind = DeckKind::from($input['kind']);

        $list = $catalogues->getCatalogueList(new CatalogueListDTO(
            search: null,
            owner_uid: $learner->uuid->value(),
            type: $kind->toListType()->value,
            sort_by: null,
            sort_dir: null,
            per_page: (int) ($input['limit'] ?? self::DEFAULT_LIMIT),
            page: (int) ($input['page'] ?? 1),
            public_only: false,
            custom_only: true,
            include_stats_counts: false,
            include_hashtags: false,
            include_jlpt_levels: false,
        ), $learner);

        return $this->respond($list, $kind);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()
                ->description('Which kind of list: '.implode(', ', DeckKind::names()).'. One kind per call.')
                ->enum(DeckKind::names())
                ->required(),
            'limit' => $schema->integer()
                ->description('How many lists per page, 1 to '.self::MAX_LIMIT.'.')
                ->min(1)
                ->max(self::MAX_LIMIT)
                ->default(self::DEFAULT_LIMIT),
            'page' => $schema->integer()
                ->description('Which page of results, starting at 1. Ask for the next page while has_more is true.')
                ->min(1)
                ->max(self::MAX_PAGE)
                ->default(1),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'results' => $schema->array()
                ->description("The learner's lists on this page, newest first. Empty when they have none of this kind.")
                ->items($schema->object([
                    'uuid' => $schema->string()->description('Identifies the list in later calls.')->required(),
                    'title' => $schema->string()->required(),
                    'description' => $schema->string()->nullable()->required(),
                    'kind' => $schema->string()->enum(DeckKind::names())->required(),
                    'items_count' => $schema->integer()->description('How many entries the list holds.')->required(),
                    'is_public' => $schema->boolean()->description('Whether anyone can see the list. False means only the learner can.')->required(),
                ]))
                ->required(),
            'total' => $schema->integer()->description('How many lists of this kind the learner has in all.')->required(),
            'has_more' => $schema->boolean()->description('Whether a later page has more lists.')->required(),
        ];
    }

    private function respond(CatalogueListResultDTO $list, DeckKind $kind): Response|ResponseFactory
    {
        return Response::structured([
            'results' => array_map(fn (CatalogueListItemDTO $item): array => $this->present($item, $kind), $list->items),
            'total' => $list->pagination['total'],
            'has_more' => $list->pagination['has_more'],
        ]);
    }

    /**
     * @return array{uuid: string, title: string, description: ?string, kind: string, items_count: int, is_public: bool}
     */
    private function present(CatalogueListItemDTO $item, DeckKind $kind): array
    {
        $catalogue = $item->catalogue;

        return [
            'uuid' => $catalogue->getUid()->value(),
            'title' => (string) $catalogue->getTitle(),
            'description' => $catalogue->getDescription()->value,
            'kind' => $kind->value,
            'items_count' => $item->itemsCount,
            'is_public' => $catalogue->getPublicity() === PublicityStatus::PUBLIC,
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(): array
    {
        return [
            'kind' => ['bail', 'required', 'string', Rule::in(DeckKind::names())],
            'limit' => ['nullable', 'integer', 'between:1,'.self::MAX_LIMIT],
            'page' => ['nullable', 'integer', 'between:1,'.self::MAX_PAGE],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        $kinds = implode(', ', DeckKind::names());
        $limit = 'must be a whole number from 1 to '.self::MAX_LIMIT.'.';
        $page = 'must be a whole number from 1 to '.self::MAX_PAGE.'.';

        return [
            'kind.required' => "is required: one of {$kinds}.",
            'kind.string' => "must be one of {$kinds}.",
            'kind.in' => "must be one of {$kinds}.",
            'limit.integer' => $limit,
            'limit.between' => $limit,
            'page.integer' => $page,
            'page.between' => $page,
        ];
    }
}
