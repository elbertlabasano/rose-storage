<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class DocumentationAccessTest extends TestCase
{
    use RefreshDatabase;

    private function bearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    public function test_guests_cannot_retrieve_guide_content_or_find_it_in_public_pages(): void
    {
        $this->getJson('/api/documentation')->assertUnauthorized()->assertJsonMissingPath('html');
        $this->get('/')->assertOk()->assertDontSee('API guide');
        foreach (['/dashboard', '/login'] as $page) {
            $this->get($page)->assertOk()->assertDontSee('Create a bucket, upload, and share')
                ->assertDontSee('Embed a public image')->assertDontSee('BASE_URL=')
                ->assertSee('data-guide-nav hidden', false);
        }
        $this->get('/docs/storage-api')->assertRedirect('/dashboard#guide')
            ->assertDontSee('Create a bucket, upload, and share');
    }

    public function test_any_active_dashboard_user_can_read_the_guide(): void
    {
        $admin = User::factory()->create();
        $ordinary = User::factory()->create();
        config(['backups.admin_user_ids' => [$admin->id]]);
        $this->bearer($ordinary->createToken('api', ['*'])->plainTextToken)
            ->getJson('/api/documentation')->assertOk();
        $this->bearer($admin->createToken('integration', ['buckets:read', 'objects:read', 'tokens:manage'])->plainTextToken)
            ->getJson('/api/documentation')->assertOk();
    }

    public function test_a_stale_public_view_route_cannot_render_the_guide(): void
    {
        Route::view('/stale-public-guide', 'storage-api');
        $this->get('/stale-public-guide')->assertNotFound()
            ->assertDontSee('Create a bucket, upload, and share');
    }

    public function test_a_password_login_can_read_the_guide_without_exposing_its_token(): void
    {
        $admin = User::factory()->create(['password' => 'admin-test-password']);
        config(['backups.admin_user_ids' => []]);
        $token = $this->postJson('/api/auth/login', ['email' => $admin->email, 'password' => 'admin-test-password'])
            ->assertOk()->json('token');
        $response = $this->bearer($token)->getJson('/api/documentation')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $html = $response->json('html');
        $this->assertStringContainsString('Create a bucket, upload, and share', $html);
        $this->assertStringContainsString('/images/product-photos/OBJECT_UUID.png', $html);
        $this->assertStringContainsString('Embed a public image', $html);
        $this->assertStringContainsString('no-store', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<!doctype', $html);
        $this->assertStringNotContainsString('<head>', $html);
        $this->assertStringNotContainsString($token, $html);
    }

    public function test_sso_browser_tokens_can_read_the_guide_without_admin_access(): void
    {
        $admin = User::factory()->create();
        config(['backups.admin_user_ids' => [], 'backups.enabled' => false]);
        $token = $admin->createToken('rose-sso-browser', ['*'], now()->addHour())->plainTextToken;
        $this->bearer($token)->getJson('/api/documentation')->assertOk();
        $this->bearer($token)->getJson('/api/backups')->assertForbidden();
    }

    public function test_expired_and_inactive_credentials_cannot_retrieve_the_guide(): void
    {
        $admin = User::factory()->create();
        config(['backups.admin_user_ids' => [$admin->id]]);
        $expired = $admin->createToken('api', ['*'], now()->subMinute())->plainTextToken;
        $this->bearer($expired)->getJson('/api/documentation')->assertUnauthorized();
        $token = $admin->createToken('api', ['*'], now()->addHour())->plainTextToken;
        $admin->forceFill(['is_active' => false])->save();
        $this->bearer($token)->getJson('/api/documentation')->assertUnauthorized()->assertJsonMissingPath('html');
    }

    public function test_guide_readers_do_not_gain_backup_access(): void
    {
        $admin = User::factory()->create();
        config(['backups.admin_user_ids' => []]);
        $token = $admin->createToken('api', ['*'])->plainTextToken;
        $this->bearer($token)->getJson('/api/documentation')->assertOk();
        $this->bearer($token)->getJson('/api/backups')->assertForbidden();
    }

    public function test_revoked_credentials_cannot_retrieve_the_guide(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('api', ['*']);
        $this->bearer($token->plainTextToken)->getJson('/api/documentation')->assertOk();
        $token->accessToken->delete();
        $this->bearer($token->plainTextToken)->getJson('/api/documentation')
            ->assertUnauthorized()->assertJsonMissingPath('html');
    }
}
