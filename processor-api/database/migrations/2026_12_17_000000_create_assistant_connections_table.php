<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * MCP-LISTS-04 (#814): one row for each learner and each assistant they approved.
 *
 * The dates cannot come from the tokens: every renewal revokes the old token pair, and
 * `passport:purge` deletes revoked ones, so the first token is the first thing to disappear.
 * Here the connection date stays for as long as the connection does.
 *
 * Nothing is lost for connections that exist already: they are copied from the tokens left.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_connections', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('oauth_clients')->cascadeOnDelete();
            $table->timestamp('connected_at');
            $table->timestamp('last_renewed_at');

            $table->unique(['user_id', 'client_id']);
        });

        $this->copyExistingConnections();
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_connections');
    }

    /**
     * Assistants are the tokens that carry the `mcp:use` scope and belong to a public client that
     * signs learners in with the authorization code grant.
     */
    private function copyExistingConnections(): void
    {
        $tokens = DB::table('oauth_access_tokens as t')
            ->join('oauth_clients as c', 'c.id', '=', 't.client_id')
            ->whereNotNull('t.user_id')
            ->whereNull('c.secret')
            ->where('t.scopes', 'like', '%"mcp:use"%')
            ->where('c.grant_types', 'like', '%"authorization_code"%')
            ->groupBy('t.user_id', 't.client_id')
            ->selectRaw('t.user_id, t.client_id, min(t.created_at) as connected_at, max(t.created_at) as last_renewed_at')
            ->get();

        foreach ($tokens as $token) {
            DB::table('assistant_connections')->insert([
                'uuid' => (string) Str::uuid(),
                'user_id' => $token->user_id,
                'client_id' => $token->client_id,
                'connected_at' => $token->connected_at,
                'last_renewed_at' => $token->last_renewed_at,
            ]);
        }
    }
};
