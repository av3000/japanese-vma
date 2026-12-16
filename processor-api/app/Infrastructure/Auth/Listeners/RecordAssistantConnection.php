<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\Listeners;

use App\Infrastructure\Auth\Passport\ApiTokenGuard;
use App\Infrastructure\Auth\Passport\AssistantClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Passport;

/**
 * Keeps the dates of "Connected assistants": Passport fires this event for the first token an
 * assistant gets and for every renewal after it.
 *
 * A connection that went unused for longer than a refresh token lives has lapsed, since its last
 * refresh token expired. The assistant's next token starts a new connection, and the row says so.
 */
final class RecordAssistantConnection
{
    public function handle(AccessTokenCreated $event): void
    {
        if (! $this->isAssistantToken($event)) {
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

    private function isAssistantToken(AccessTokenCreated $event): bool
    {
        $token = Passport::token()->newQuery()->find($event->tokenId);

        return $token !== null
            && in_array(ApiTokenGuard::ASSISTANT_SCOPE, (array) $token->scopes, true)
            && AssistantClient::is(Passport::client()->newQuery()->find($event->clientId));
    }
}
