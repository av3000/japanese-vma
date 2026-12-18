<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\Listeners;

use App\Infrastructure\Auth\Passport\ApiTokenGuard;
use App\Infrastructure\Auth\Passport\AssistantClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Passport;
use Throwable;

/**
 * Keeps the dates of "Connected assistants": Passport fires this event for the first token an
 * assistant gets and for every renewal after it.
 *
 * A connection that went unused for longer than a refresh token lives has lapsed, since its last
 * refresh token expired. The assistant's next token starts a new connection, and the row says so.
 *
 * This runs inside token issuing, for every login and registration as well, so it must neither slow
 * those down nor stop a learner from connecting: the client is checked first, from a cached answer,
 * and a failed write is reported and swallowed. A missing date is a worse page,
 * not a refused sign-in.
 */
final class RecordAssistantConnection
{
    private const CLIENT_CACHE_SECONDS = 300;

    public function handle(AccessTokenCreated $event): void
    {
        try {
            // A transaction (a savepoint inside an open one) so a failed statement cannot poison the
            // surrounding token-issuing work on PostgreSQL.
            DB::transaction(fn () => $this->record($event));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function record(AccessTokenCreated $event): void
    {
        if (! $this->isAssistantClient((string) $event->clientId) || ! $this->carriesAssistantScope($event)) {
            return;
        }

        $now = now();

        $created = DB::table('assistant_connections')->insertOrIgnore([
            'uuid' => (string) Str::uuid(),
            'user_id' => $event->userId,
            'client_id' => $event->clientId,
            'connected_at' => $now,
            'last_renewed_at' => $now,
        ]);

        if ($created > 0) {
            return;
        }

        $connection = DB::table('assistant_connections')
            ->where('user_id', $event->userId)
            ->where('client_id', $event->clientId);

        $lapsed = Carbon::parse($connection->value('last_renewed_at'))
            ->add(Passport::refreshTokensExpireIn())
            ->isBefore($now);

        $connection->update($lapsed
            ? ['connected_at' => $now, 'last_renewed_at' => $now]
            : ['last_renewed_at' => $now]);
    }

    /**
     * Whether the client is an assistant's. Clients are never edited into another kind, so the answer
     * is cached; only the answer is, never the client row.
     */
    private function isAssistantClient(string $clientId): bool
    {
        return Cache::remember(
            'assistant-connections.is-assistant-client.v1.'.$clientId,
            self::CLIENT_CACHE_SECONDS,
            static fn (): bool => AssistantClient::is(Passport::client()->newQuery()->find($clientId)),
        );
    }

    private function carriesAssistantScope(AccessTokenCreated $event): bool
    {
        $token = Passport::token()->newQuery()->find($event->tokenId);

        return $token !== null && in_array(ApiTokenGuard::ASSISTANT_SCOPE, (array) $token->scopes, true);
    }
}
