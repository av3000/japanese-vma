<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MCP-LISTS-06 (#816): an assistant saves a finished quiz with a key it makes up, so that sending
 * the same call again (a timeout, a retry) returns the first session instead of a second one.
 *
 * Additive on purpose, so a deploy and a rollback both work. Both columns are nullable with no
 * default, which is what a row written by the previous release holds, and the previous release
 * never reads or writes them. The unique index is on (user, key): PostgreSQL treats NULLs as
 * distinct in a unique index, so any number of sessions without a key stay allowed. The
 * fingerprint is a hash of what was saved, to tell a repeat of the same quiz from a different
 * quiz sent under the same key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('study_sessions', function (Blueprint $table): void {
            $table->string('client_key', 64)->nullable();
            $table->string('client_fingerprint', 64)->nullable();
            $table->unique(['user_id', 'client_key'], 'study_sessions_user_client_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('study_sessions', function (Blueprint $table): void {
            $table->dropUnique('study_sessions_user_client_key_unique');
            $table->dropColumn(['client_key', 'client_fingerprint']);
        });
    }
};
