<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\Passport;

use App\Application\Auth\DTOs\AuthenticatedUser;
use App\Application\Auth\Interfaces\Services\ConnectedAssistantServiceInterface;
use App\Domain\Auth\DTOs\ConnectedAssistant;
use App\Domain\Auth\Errors\AssistantErrors;
use App\Domain\Shared\ValueObjects\EntityId;
use App\Shared\Results\Result;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Connected assistants on top of Passport's tables and the `assistant_connections` rows that keep
 * the dates (see the migration for why the dates are not read from the tokens).
 *
 * An assistant is listed while it can still get access: a token of this learner that is not revoked
 * and either has not expired, or has a refresh token that has not been used up or expired. After the
 * refresh token expires the assistant has to ask the learner again, so there is nothing to remove.
 */
final class PassportConnectedAssistantService implements ConnectedAssistantServiceInterface
{
    public function listFor(AuthenticatedUser $learner): Result
    {
        $rows = DB::table('assistant_connections as a')
            ->join('oauth_clients as c', 'c.id', '=', 'a.client_id')
            ->where('a.user_id', $learner->id->value())
            ->whereExists(fn (Builder $tokens) => $this->liveTokens($tokens, 'a.user_id', 'a.client_id'))
            ->orderByDesc('a.last_renewed_at')
            ->orderByDesc('a.id')
            ->get(['a.uuid', 'a.connected_at', 'a.last_renewed_at', 'c.name', 'c.redirect_uris']);

        return Result::success($rows->map(fn (object $row): ConnectedAssistant => new ConnectedAssistant(
            uuid: EntityId::from($row->uuid),
            name: (string) $row->name,
            redirectUri: self::firstRedirectUri($row->redirect_uris),
            connectedAt: Carbon::parse($row->connected_at)->toDateTimeImmutable(),
            lastRenewedAt: Carbon::parse($row->last_renewed_at)->toDateTimeImmutable(),
        ))->all());
    }

    public function remove(AuthenticatedUser $learner, EntityId $connection): Result
    {
        $row = DB::table('assistant_connections')
            ->where('uuid', $connection->value())
            ->where('user_id', $learner->id->value())
            ->first(['id', 'client_id']);

        if ($row === null) {
            return Result::failure(AssistantErrors::notFound());
        }

        // A renewal that passed Passport's checks a moment before this transaction writes its new token
        // pair a moment after it, and the listener then records a new connection. Locking the row here
        // would not stop that, because the tokens are written outside this transaction. The learner then
        // really does have live access, so the page shows it again and it can be removed again.
        DB::transaction(function () use ($learner, $row): void {
            $tokenIds = fn (Builder $tokens) => $tokens->select('id')->from('oauth_access_tokens')
                ->where('user_id', $learner->id->value())
                ->where('client_id', $row->client_id);

            // Refresh tokens first: they are found through the access tokens that are about to be revoked.
            DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);
            DB::table('oauth_access_tokens')
                ->where('user_id', $learner->id->value())
                ->where('client_id', $row->client_id)
                ->update(['revoked' => true]);
            DB::table('oauth_auth_codes')
                ->where('user_id', $learner->id->value())
                ->where('client_id', $row->client_id)
                ->update(['revoked' => true]);

            DB::table('assistant_connections')->where('id', $row->id)->delete();
        });

        return Result::success();
    }

    private function liveTokens(Builder $tokens, string $userColumn, string $clientColumn): Builder
    {
        $now = now();

        return $tokens->selectRaw('1')
            ->from('oauth_access_tokens as t')
            ->whereColumn('t.user_id', $userColumn)
            ->whereColumn('t.client_id', $clientColumn)
            ->where('t.revoked', false)
            ->where('t.scopes', 'like', '%"'.ApiTokenGuard::ASSISTANT_SCOPE.'"%')
            ->where(fn (Builder $live) => $live
                ->where('t.expires_at', '>', $now)
                ->orWhereExists(fn (Builder $refresh) => $refresh->selectRaw('1')
                    ->from('oauth_refresh_tokens as r')
                    ->whereColumn('r.access_token_id', 't.id')
                    ->where('r.revoked', false)
                    ->where(fn (Builder $open) => $open->whereNull('r.expires_at')->orWhere('r.expires_at', '>', $now))));
    }

    private static function firstRedirectUri(?string $redirectUris): string
    {
        $decoded = $redirectUris === null ? [] : json_decode($redirectUris, true);

        return is_array($decoded) && isset($decoded[0]) && is_string($decoded[0]) ? $decoded[0] : '';
    }
}
