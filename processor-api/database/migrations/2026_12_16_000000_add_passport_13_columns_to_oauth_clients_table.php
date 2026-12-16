<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Passport 13 describes a client by what it may do (`grant_types`) instead of by flags, and by who
 * owns it (`owner_type`, `owner_id`). It still reads the old columns, but then it has to guess the
 * grants, and it guesses that a personal access client is also a client-credentials client. With
 * integer client ids that guess matters: the first user and the first client both have id 1, so
 * the first user's personal access token would be refused as a client-credentials token.
 *
 * This migration only adds the new columns and fills them. The old columns stay, so the release
 * still running Passport 12 while this one rolls out can keep issuing tokens (it reads
 * `personal_access_client`), and a rollback of the web image stays safe. Passport 13 ignores the
 * old columns once `grant_types` is set. A later migration drops them, once no Passport 12 release
 * can run any more.
 *
 * Every row keeps its id, so no token issued before this migration is invalidated. `down()` copies
 * what the new columns say back into the old ones, which is only exact before a client with a
 * grant the old columns cannot express (such as `client_credentials`) or a UUID id is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('oauth_clients', function (Blueprint $table): void {
            $table->nullableMorphs('owner');
            $table->text('redirect_uris')->nullable();
            $table->text('grant_types')->nullable();
        });

        $ownerType = (string) config('auth.providers.'.config('auth.guards.api.provider', 'users').'.model');

        foreach (DB::table('oauth_clients')->get() as $client) {
            DB::table('oauth_clients')->where('id', $client->id)->update([
                'owner_type' => $client->user_id === null ? null : $ownerType,
                'owner_id' => $client->user_id,
                'redirect_uris' => json_encode($this->redirectUris($client)),
                'grant_types' => json_encode($this->grantTypes($client)),
            ]);
        }

        Schema::table('oauth_clients', function (Blueprint $table): void {
            $table->text('redirect_uris')->nullable(false)->change();
            $table->text('grant_types')->nullable(false)->change();

            // Passport 13 stores a client without these, so they need a value of their own.
            $table->text('redirect')->default('')->change();
            $table->boolean('personal_access_client')->default(false)->change();
            $table->boolean('password_client')->default(false)->change();
        });
    }

    public function down(): void
    {
        foreach (DB::table('oauth_clients')->get() as $client) {
            $grantTypes = json_decode($client->grant_types, true) ?: [];

            DB::table('oauth_clients')->where('id', $client->id)->update([
                'user_id' => $client->owner_id,
                'redirect' => implode(',', json_decode($client->redirect_uris, true) ?: []),
                'personal_access_client' => in_array('personal_access', $grantTypes, true),
                'password_client' => in_array('password', $grantTypes, true),
            ]);
        }

        Schema::table('oauth_clients', function (Blueprint $table): void {
            $table->dropMorphs('owner');
            $table->dropColumn(['redirect_uris', 'grant_types']);
        });

        Schema::table('oauth_clients', function (Blueprint $table): void {
            $table->text('redirect')->default(null)->change();
            $table->boolean('personal_access_client')->default(null)->change();
            $table->boolean('password_client')->default(null)->change();
        });
    }

    /**
     * @return list<string>
     */
    private function redirectUris(object $client): array
    {
        return array_values(array_filter(explode(',', (string) $client->redirect)));
    }

    /**
     * The grants Passport 12 gave the client. A personal access client and a password client get
     * only their own grant, so no client-credentials guess is carried over to them.
     *
     * @return list<string>
     */
    private function grantTypes(object $client): array
    {
        if ($client->personal_access_client) {
            return ['personal_access'];
        }

        if ($client->password_client) {
            return ['password', 'refresh_token'];
        }

        $hasRedirect = $this->redirectUris($client) !== [];
        $confidential = ! empty($client->secret);

        return array_keys(array_filter([
            'authorization_code' => $hasRedirect,
            'client_credentials' => $confidential && $client->user_id === null,
            'implicit' => $hasRedirect,
            'refresh_token' => true,
        ]));
    }
};
