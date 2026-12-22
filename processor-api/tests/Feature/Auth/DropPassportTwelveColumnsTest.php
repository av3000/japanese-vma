<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\ClientRepository;
use Tests\Support\PassportTwelveClients;
use Tests\Support\SeedsBaselineData;
use Tests\TestCase;

/**
 * The migration that removes what Passport 12 needed from `oauth_clients`, and what its `down` puts
 * back.
 *
 * Production holds clients and tokens written by Passport 12 and migrated by the Passport 13
 * release, so the token test rebuilds that history before running the drop.
 */
final class DropPassportTwelveColumnsTest extends TestCase
{
    use PassportTwelveClients;
    use RefreshDatabase;
    use SeedsBaselineData;

    private const PASSPORT_13_MIGRATION = 'database/migrations/2026_12_16_000000_add_passport_13_columns_to_oauth_clients_table.php';

    private const DROP_MIGRATION = 'database/migrations/2026_12_18_000000_drop_passport_12_columns_from_oauth_clients_table.php';

    private const OLD_COLUMNS = ['user_id', 'redirect', 'personal_access_client', 'password_client'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedBaselineData();
    }

    public function test_the_old_columns_and_the_old_table_are_gone(): void
    {
        foreach (self::OLD_COLUMNS as $column) {
            self::assertFalse(Schema::hasColumn('oauth_clients', $column), "{$column} should be dropped");
        }

        foreach (['grant_types', 'redirect_uris', 'owner_type', 'owner_id'] as $column) {
            self::assertTrue(Schema::hasColumn('oauth_clients', $column), "{$column} should stay");
        }

        self::assertFalse(Schema::hasTable('oauth_personal_access_clients'));
    }

    public function test_an_existing_personal_access_token_still_signs_in(): void
    {
        $this->rollBackDropMigration();
        $this->rollBackPassport13Migration();

        // The first user and the personal access client share an id, as they do on a fresh install.
        // Postgres sequences do not roll back with the test transaction, so the id is set explicitly.
        $user = User::factory()->create();
        $this->insertPassport12Client(['id' => $user->id, 'personal_access_client' => true, 'secret' => 'plain-secret']);
        $token = $user->createToken('stored-by-passport-12')->accessToken;

        $this->runPassport13Migration();
        $this->runDropMigration();

        $this->signedInRequest($token)->assertOk()->assertJsonPath('data.uuid', $user->uuid);
    }

    public function test_assistant_clients_keep_their_rows_through_up_and_down(): void
    {
        $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient(
            'Assistant',
            ['http://localhost/cb'],
            confidential: false,
        );
        $before = (array) DB::table('oauth_clients')->where('id', $client->id)->first(['id', 'name', 'grant_types', 'redirect_uris']);

        $this->rollBackDropMigration();

        $old = DB::table('oauth_clients')->where('id', $client->id)->first();
        self::assertSame('http://localhost/cb', $old->redirect);
        self::assertFalse((bool) $old->personal_access_client);
        self::assertFalse((bool) $old->password_client);
        self::assertNull($old->user_id);

        $this->runDropMigration();

        self::assertSame($before, (array) DB::table('oauth_clients')->where('id', $client->id)->first(['id', 'name', 'grant_types', 'redirect_uris']));
    }

    public function test_down_restores_the_shape_the_previous_migration_left(): void
    {
        $personal = app(ClientRepository::class)->createPersonalAccessGrantClient('Personal');

        $this->rollBackDropMigration();

        self::assertSame(
            [$personal->id],
            DB::table('oauth_personal_access_clients')->pluck('client_id')->map(fn ($id): int => (int) $id)->all(),
        );
        self::assertTrue((bool) DB::table('oauth_clients')->where('id', $personal->id)->value('personal_access_client'));

        // Passport 13 stores a client without naming the old columns, so they need defaults.
        DB::table('oauth_clients')->insert([
            'name' => 'Stored by Passport 13',
            'secret' => null,
            'redirect_uris' => '[]',
            'grant_types' => '["refresh_token"]',
            'revoked' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        self::assertSame(1, DB::table('pg_indexes')->where('indexname', 'oauth_clients_user_id_index')->count());
    }

    public function test_down_gives_user_id_only_to_a_client_owned_by_a_user(): void
    {
        $user = User::factory()->create();
        $ownedByUser = $this->insertOwnedClient(User::class, $user->id);
        $ownedByOther = $this->insertOwnedClient('App\Other', 7);

        $this->rollBackDropMigration();

        self::assertSame($user->id, (int) DB::table('oauth_clients')->where('id', $ownedByUser)->value('user_id'));
        self::assertNull(DB::table('oauth_clients')->where('id', $ownedByOther)->value('user_id'));
    }

    public function test_both_migrations_roll_back_in_order(): void
    {
        $this->rollBackDropMigration();
        $this->rollBackPassport13Migration();
        $this->runPassport13Migration();
        $this->runDropMigration();

        foreach (self::OLD_COLUMNS as $column) {
            self::assertFalse(Schema::hasColumn('oauth_clients', $column));
        }
        self::assertTrue(Schema::hasColumn('oauth_clients', 'grant_types'));
        self::assertFalse(Schema::hasTable('oauth_personal_access_clients'));
    }

    private function insertOwnedClient(string $ownerType, int $ownerId): int
    {
        return (int) DB::table('oauth_clients')->insertGetId([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'name' => 'Owned client',
            'secret' => null,
            'redirect_uris' => '[]',
            'grant_types' => '["refresh_token"]',
            'revoked' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function rollBackDropMigration(): void
    {
        Artisan::call('migrate:rollback', ['--path' => self::DROP_MIGRATION, '--force' => true]);

        self::assertTrue(Schema::hasColumn('oauth_clients', 'redirect'));
        self::assertTrue(Schema::hasTable('oauth_personal_access_clients'));
    }

    private function runDropMigration(): void
    {
        Artisan::call('migrate', ['--path' => self::DROP_MIGRATION, '--force' => true]);

        self::assertFalse(Schema::hasColumn('oauth_clients', 'redirect'));
    }

    private function rollBackPassport13Migration(): void
    {
        Artisan::call('migrate:rollback', ['--path' => self::PASSPORT_13_MIGRATION, '--force' => true]);

        self::assertFalse(Schema::hasColumn('oauth_clients', 'grant_types'));
    }

    private function runPassport13Migration(): void
    {
        Artisan::call('migrate', ['--path' => self::PASSPORT_13_MIGRATION, '--force' => true]);

        self::assertTrue(Schema::hasColumn('oauth_clients', 'grant_types'));
    }
}
