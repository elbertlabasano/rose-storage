<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecurityRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_production_seeding_cannot_create_or_reset_an_account(): void
    {
        $user = User::factory()->create(['email' => env('SEED_ADMIN_EMAIL', 'admin@example.com'), 'password' => 'existing-secret-password']);
        $this->app->instance('env', 'production');
        try {
            (new AdminUserSeeder)->run();
            $this->fail('Production seeding must be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('AdminUserSeeder is disabled in production.', $exception->getMessage());
        } finally {
            $this->app->instance('env', 'testing');
        }
        $this->assertTrue(Hash::check('existing-secret-password', $user->fresh()->password));
        $this->assertDatabaseCount('users', 1);
    }

    public function test_downloads_cannot_be_cached_past_visibility_changes_or_signature_expiry(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $bucket = $user->buckets()->create(['name' => 'cache-test']);
        $this->withToken($user->createToken('api', ['*'])->plainTextToken);
        $upload = $this->post('/api/buckets/'.$bucket->id.'/objects', ['file' => UploadedFile::fake()->create('report.txt', 1, 'text/plain'), 'visibility' => 'public'])->assertCreated();
        $id = $upload->json('data.id');
        $public = $upload->json('data.public_url');
        $this->get($public)->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $url = $this->postJson('/api/objects/'.$id.'/private-url', ['expires_in' => 5])->assertOk()->json('url');
        $this->get($url)->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->patchJson('/api/objects/'.$id.'/visibility', ['visibility' => 'private'])->assertOk();
        $this->get($public)->assertNotFound();
        $this->get($url)->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->travel(6)->seconds();
        $this->get($url)->assertForbidden();
    }

    public function test_bucket_pagination_reaches_every_owned_bucket_without_duplicates(): void
    {
        $user = User::factory()->create();
        for ($i = 0; $i < 51; $i++) {
            $user->buckets()->create(['name' => 'bucket-'.$i]);
        }
        User::factory()->create()->buckets()->create(['name' => 'someone-else']);
        $this->withToken($user->createToken('listing', ['buckets:read'])->plainTextToken);
        $first = $this->getJson('/api/buckets')->assertOk()->assertJsonPath('data.total', 51)->assertJsonCount(50, 'data.data');
        $second = $this->getJson('/api/buckets?page=2')->assertOk()->assertJsonCount(1, 'data.data');
        $ids = array_merge(array_column($first->json('data.data'), 'id'), array_column($second->json('data.data'), 'id'));
        $this->assertCount(51, array_unique($ids));
        $this->getJson('/api/buckets?page=0')->assertUnprocessable();
    }

    public function test_dashboard_renders_the_expiry_origin_and_pagination_controls(): void
    {
        $this->get('/dashboard')->assertOk()->assertSee('id="tokenExpiresAt"', false)
            ->assertSee('id="tokenOrigins"', false)->assertSee('id="tokenStatusFilter"', false)
            ->assertSee('id="nextBucketPage"', false)->assertSee('id="nextTokenPage"', false);
    }
}
