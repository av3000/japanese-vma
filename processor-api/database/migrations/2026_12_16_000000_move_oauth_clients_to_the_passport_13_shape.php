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
 * Every row keeps its id, so no token issued before this migration is invalidated.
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
            $table->dropColumn(['user_id', 'redirect', 'personal_access_client', 'password_client']);
        });

        Schema::table('oauth_clients', function (Blueprint $table): void {
            $table->text('redirect_uris')->nullable(false)->change();
            $table->text('grant_types')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('oauth_clients', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->text('redirect')->default('');
            $table->boolean('personal_access_client')->default(false);
            $table->boolean('password_client')->default(false);
        });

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
