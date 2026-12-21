<?php

declare(strict_types=1);

namespace App\Mcp\Servers;

use App\Mcp\Tools\AddToListTool;
use App\Mcp\Tools\FindArticlesTool;
use App\Mcp\Tools\FindDecksTool;
use App\Mcp\Tools\GetMyFlashcardsTool;
use App\Mcp\Tools\LookupKanjiTool;
use App\Mcp\Tools\LookupWordTool;
use App\Mcp\Tools\MyListsTool;
use App\Mcp\Tools\ReadArticleTool;
use App\Mcp\Tools\RecordStudySessionTool;
use App\Mcp\Tools\RemoveFromListTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * The server a learner signs in to: the six public tools, so that one connection is enough, plus the
 * ones that need to know who is asking. `/mcp/study` stays as it is and never looks at a token.
 */
#[Name('Japanese study (signed in)')]
#[Version('1.0.0')]
#[Instructions(<<<'TEXT'
Access to a Japanese learning platform's study data for the learner who signed in. Most tools only read. add_to_list, remove_from_list and record_study_session change the learner's data (their lists, and their saved quizzes): ask the learner before using them, unless they asked for the change.
Tools: lookup_word (dictionary words), lookup_kanji (one kanji with example words, or kanji by meaning), find_articles and read_article (reading texts), find_decks and get_flashcards (public flashcard lists), my_lists (the learner's own lists, private ones included), add_to_list and remove_from_list (put a kanji, word or radical on one of those lists, or take it off), and record_study_session (save a finished quiz).
Chains: find_articles → read_article, find_decks → get_flashcards, my_lists → get_flashcards → record_study_session, and lookup_word or lookup_kanji → add_to_list (with a uuid from my_lists). Search first, then open one result by its uuid. get_flashcards takes a uuid from find_decks or from my_lists, and works for the learner's private lists too.
Only the learner's own lists can be changed, and an item must be the same kind as the list.
JLPT levels are N5 (easiest) to N1. An item without an assigned level has level null. Word levels may be missing until dictionary levels are backfilled, so a level filter on words can find nothing.
Lists are paged: a tool takes limit (at most 20) and page, and answers has_more when another page exists.
TEXT)]
class MyStudyServer extends Server
{
    /** @var array<int, class-string<Server\Tool>> */
    protected array $tools = [
        LookupWordTool::class,
        LookupKanjiTool::class,
        FindArticlesTool::class,
        ReadArticleTool::class,
        FindDecksTool::class,
        GetMyFlashcardsTool::class,
        MyListsTool::class,
        AddToListTool::class,
        RemoveFromListTool::class,
        RecordStudySessionTool::class,
    ];
}
