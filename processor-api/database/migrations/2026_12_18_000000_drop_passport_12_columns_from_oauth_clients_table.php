<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Drops what only Passport 12 read: `user_id`, `redirect`, `personal_access_client` and
 * `password_client` on `oauth_clients`, and the `oauth_personal_access_clients` table. Passport 13
 * describes a client by `grant_types`, `redirect_uris`, `owner_type` and `owner_id`, which the
 * migration that added them filled in for every existing client.
 *
 * Ship this in a release after the one that added the new columns has been live in production. That
 * release kept the old columns so the previous release could keep serving while a deploy ran, and so
 * a web image rollback stayed safe. Once this migration has run, no image older than the Passport 13
 * release can start: it would look for the dropped table and columns. Never let both migrations run
 * in one deploy, because the migration runs before the new image takes over.
 *
 * `down()` puts the old shape back from the new columns, with the defaults the earlier migration
 * left (`''`, `false`, `false`, so Passport 13 can still insert a client without naming them). It is
 * exact for a client owned by a user and an integer id. A client owned by anything else gets no
 * `user_id`, and the old table's original timestamps are not restored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('oauth_clients', function (Blueprint $table): void {
            $table->dropColumn(['user_id', 'redirect', 'personal_access_client', 'password_client']);
        });

        Schema::dropIfExists('oauth_personal_access_clients');
    }

    public function down(): void
    {
        Schema::create('oauth_personal_access_clients', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('client_id');
            $table->timestamps();
        });

        Schema::table('oauth_clients', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->text('redirect')->default('');
            $table->boolean('personal_access_client')->default(false);
            $table->boolean('password_client')->default(false);
        });

        $userModel = (string) config('auth.providers.'.config('auth.guards.api.provider', 'users').'.model');

        DB::table('oauth_clients')->chunkById(200, function ($clients) use ($userModel): void {
            foreach ($clients as $client) {
                $grantTypes = json_decode($client->grant_types, true) ?: [];
                $isPersonalAccessClient = in_array('personal_access', $grantTypes, true);

                DB::table('oauth_clients')->where('id', $client->id)->update([
                    'user_id' => $client->owner_type === $userModel ? $client->owner_id : null,
                    'redirect' => implode(',', json_decode($client->redirect_uris, true) ?: []),
                    'personal_access_client' => $isPersonalAccessClient,
                    'password_client' => in_array('password', $grantTypes, true),
                ]);

                if ($isPersonalAccessClient) {
                    DB::table('oauth_personal_access_clients')->insert([
                        'client_id' => $client->id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        });
    }
};
