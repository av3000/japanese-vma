<?php

declare(strict_types=1);

namespace App\Mcp\Servers;

use App\Mcp\Tools\FindArticlesTool;
use App\Mcp\Tools\FindDecksTool;
use App\Mcp\Tools\GetMyFlashcardsTool;
use App\Mcp\Tools\LookupKanjiTool;
use App\Mcp\Tools\LookupWordTool;
use App\Mcp\Tools\MyListsTool;
use App\Mcp\Tools\ReadArticleTool;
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
Access to a Japanese learning platform's study data for the learner who signed in. Every tool here only reads; nothing changes any data.
Tools: lookup_word (dictionary words), lookup_kanji (one kanji with example words, or kanji by meaning), find_articles and read_article (reading texts), find_decks and get_flashcards (public flashcard lists), and my_lists (the learner's own lists, private ones included).
Three chains: find_articles → read_article, find_decks → get_flashcards, and my_lists → get_flashcards. Search first, then open one result by its uuid. get_flashcards takes a uuid from find_decks or from my_lists, and works for the learner's private lists too.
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
    ];
}
