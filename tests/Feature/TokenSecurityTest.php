<?php

namespace Tests\Feature;

use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\TokenAccessPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TokenSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function bearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    private function issue(string $token, array $data = [])
    {
        return $this->bearer($token)->postJson('/api/access-tokens', array_replace([
            'name' => 'Integration', 'abilities' => ['buckets:read'],
        ], $data));
    }

    public function test_disabling_an_account_blocks_existing_tokens_and_backups(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('api', ['*'])->plainTextToken;
        config(['backups.admin_user_ids' => [$user->id]]);
        $this->bearer($token)->getJson('/api/buckets')->assertOk();
        $user->forceFill(['is_active' => false])->save();
        $this->bearer($token)->getJson('/api/buckets')->assertUnauthorized();
        $this->bearer($token)->getJson('/api/backups')->assertUnauthorized();
        $this->issue($token)->assertUnauthorized();
    }

    public function test_one_creation_request_inserts_one_integration_token(): void
    {
        $user = User::factory()->create();
        $login = $user->createToken('api', ['*'])->plainTextToken;
        $response = $this->issue($login, ['name' => 'One integration'])->assertCreated();
        $this->assertSame(1, $user->tokens()->where('name', 'One integration')->count());
        $this->assertDatabaseCount('personal_access_tokens', 2);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $response->json('data.id'), 'name' => 'One integration']);
    }

    public function test_scoped_managers_cannot_escalate_abilities_or_expiry(): void
    {
        $user = User::factory()->create();
        $parent = $user->createToken('manager', ['tokens:manage', 'buckets:read'], now()->addHour());
        $this->issue($parent->plainTextToken, ['abilities' => ['objects:delete']])->assertUnprocessable()->assertJsonValidationErrors('abilities');
        $this->issue($parent->plainTextToken, ['expires_in' => 7200])->assertUnprocessable()->assertJsonValidationErrors('expires_at');
        $response = $this->issue($parent->plainTextToken)->assertCreated();
        $child = PersonalAccessToken::findOrFail($response->json('data.id'));
        $this->assertSame($parent->accessToken->id, $child->parent_token_id);
        $this->assertTrue($child->expires_at->equalTo($parent->accessToken->expires_at));
        $this->bearer($response->json('token'))->getJson('/api/buckets')->assertOk();
        $this->bearer($response->json('token'))->postJson('/api/buckets', ['name' => 'denied'])->assertForbidden();
    }

    public function test_revoking_a_parent_revokes_the_entire_delegated_chain(): void
    {
        $user = User::factory()->create();
        $parent = $user->createToken('manager', ['tokens:manage', 'buckets:read'], now()->addHour());
        $child = $this->issue($parent->plainTextToken, ['abilities' => ['tokens:manage', 'buckets:read']])->assertCreated();
        $grandchild = $this->issue($child->json('token'))->assertCreated();
        $admin = $user->createToken('api', ['*'])->plainTextToken;
        $this->bearer($admin)->deleteJson('/api/access-tokens/'.$parent->accessToken->id)->assertOk();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $child->json('data.id')]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $grandchild->json('data.id')]);
        $this->bearer($grandchild->json('token'))->getJson('/api/buckets')->assertUnauthorized();
    }

    public function test_integration_tokens_survive_browser_logout(): void
    {
        $user = User::factory()->create();
        $login = $user->createToken('api', ['*'], now()->addHour())->plainTextToken;
        $response = $this->issue($login, ['expires_in' => 604800])->assertCreated()->assertJsonPath('data.parent_token_id', null);
        $this->bearer($login)->postJson('/api/auth/logout')->assertOk();
        $this->travel(2)->hours();
        $this->bearer($response->json('token'))->getJson('/api/buckets')->assertOk();
    }

    public function test_token_expiry_is_fixed_and_rejected_at_the_exact_boundary(): void
    {
        $this->travelTo(now()->startOfSecond());
        $user = User::factory()->create();
        $login = $user->createToken('api', ['*'])->plainTextToken;
        $response = $this->issue($login, ['expires_in' => 120])->assertCreated();
        $expires = $response->json('data.expires_at');
        $this->travel(60)->seconds();
        $this->bearer($response->json('token'))->getJson('/api/buckets')->assertOk();
        $this->assertSame($expires, PersonalAccessToken::findOrFail($response->json('data.id'))->expires_at->toISOString());
        $this->travel(60)->seconds();
        $this->bearer($response->json('token'))->getJson('/api/buckets')->assertUnauthorized();
    }

    public function test_default_and_absolute_expiry_respect_server_configuration(): void
    {
        $this->travelTo(now()->startOfSecond());
        config(['sanctum.token_max_seconds' => 7200, 'sanctum.token_default_seconds' => 86400]);
        $user = User::factory()->create();
        $login = $user->createToken('api', ['*'])->plainTextToken;
        $default = $this->issue($login)->assertCreated();
        $this->assertSame(now()->addHours(2)->toISOString(), $default->json('data.expires_at'));
        $expiry = now()->addMinutes(90)->toISOString();
        $this->issue($login, ['expires_at' => $expiry])->assertCreated()->assertJsonPath('data.expires_at', $expiry);
        $this->issue($login, ['expires_at' => now()->addMinutes(90)->format('Y-m-d\TH:i:s')])->assertUnprocessable();
        foreach ([['expires_in' => null], ['expires_in' => 0], ['expires_in' => 'abc'], ['expires_in' => 7201], ['expires_in' => 60, 'expires_at' => $expiry], ['expires_at' => now()->subMinute()->toISOString()], ['expires_at' => now()->addHours(3)->toISOString()]] as $invalid) {
            $this->issue($login, $invalid)->assertUnprocessable();
        }
    }

    public function test_allowed_origins_are_normalized_and_checked_on_every_request(): void
    {
        $user = User::factory()->create();
        $login = $user->createToken('api', ['*'])->plainTextToken;
        $response = $this->issue($login, ['allowed_origins' => ['https://APP.example.com:443/', 'http://localhost:3000']])->assertCreated()
            ->assertJsonPath('data.allowed_origins', ['https://app.example.com', 'http://localhost:3000']);
        $token = $response->json('token');
        $this->bearer($token)->getJson('/api/buckets')->assertUnauthorized();
        foreach (['null', 'http://app.example.com', 'https://evil.app.example.com', 'https://app.example.com.evil.test', 'https://app.example.com:444'] as $origin) {
            $this->bearer($token)->withHeader('Origin', $origin)->getJson('/api/buckets')->assertUnauthorized();
        }
        $this->bearer($token)->withHeader('Origin', 'https://app.example.com')->getJson('/api/buckets')->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', 'https://app.example.com');
        $this->bearer($token)->withHeader('Origin', 'http://localhost:3000')->getJson('/api/buckets')->assertOk();
    }

    public function test_browser_preflight_works_without_a_bearer_token_but_does_not_authorize_access(): void
    {
        $this->withHeaders(['Origin' => 'https://app.example.com', 'Access-Control-Request-Method' => 'GET', 'Access-Control-Request-Headers' => 'authorization,content-type'])
            ->options('/api/buckets')->assertNoContent()->assertHeader('Access-Control-Allow-Origin', 'https://app.example.com');
        $this->getJson('/api/buckets')->assertUnauthorized();
    }

    public function test_invalid_origins_are_rejected_without_creating_a_token(): void
    {
        $user = User::factory()->create();
        $login = $user->createToken('api', ['*'])->plainTextToken;
        foreach (['example.com', '*', 'https://*.example.com', 'https://app.example.com/path', 'https://user@app.example.com', 'https://app.example.com?x=1', 'https://app.example.com#x', 'https://app.example.com:99999', ['https://app.example.com']] as $invalid) {
            $this->issue($login, ['allowed_origins' => [$invalid]])->assertUnprocessable()->assertJsonValidationErrors('allowed_origins.0');
        }
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_origin_restrictions_are_inherited_and_cannot_be_widened(): void
    {
        $user = User::factory()->create();
        $parent = $user->createToken('manager', ['tokens:manage', 'buckets:read'], now()->addHour());
        $parent->accessToken->forceFill(['allowed_origins' => ['https://app.example.com']])->save();
        $this->withHeader('Origin', 'https://app.example.com');
        $this->issue($parent->plainTextToken, ['allowed_origins' => ['https://other.example.com']])->assertUnprocessable();
        $response = $this->issue($parent->plainTextToken, ['allowed_origins' => []])->assertCreated()->assertJsonPath('data.allowed_origins', ['https://app.example.com']);
        $this->withoutHeader('Origin');
        $this->bearer($response->json('token'))->getJson('/api/buckets')->assertUnauthorized();
    }

    public function test_token_history_filters_expired_credentials_and_is_owner_scoped(): void
    {
        $user = User::factory()->create();
        $login = $user->createToken('api', ['*'])->plainTextToken;
        $expired = $user->createToken('expired', ['buckets:read'], now()->subMinute());
        User::factory()->create()->createToken('other', ['*']);
        $this->bearer($login)->getJson('/api/access-tokens?status=active')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'active')->assertJsonPath('meta.current_token_id', (int) explode('|', $login)[0]);
        $this->bearer($login)->getJson('/api/access-tokens?status=expired')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $expired->accessToken->id)->assertJsonPath('data.0.status', 'expired')->assertJsonPath('data.0.expires_in', 0);
        $this->bearer($login)->getJson('/api/access-tokens?status=all')->assertOk()->assertJsonCount(2, 'data');
        $other = User::factory()->create()->createToken('other-manager', ['tokens:manage'])->plainTextToken;
        $this->bearer($other)->deleteJson('/api/access-tokens/'.$expired->accessToken->id)->assertNotFound();
    }

    public function test_delegation_depth_is_bounded_and_expired_ancestors_block_children(): void
    {
        $user = User::factory()->create();
        $root = $user->createToken('manager', ['tokens:manage', 'buckets:read'], now()->addHour());
        $token = $root->plainTextToken;
        for ($depth = 0; $depth < TokenAccessPolicy::MAX_DEPTH; $depth++) {
            $token = $this->issue($token, ['abilities' => ['tokens:manage', 'buckets:read']])->assertCreated()->json('token');
        }
        $this->issue($token)->assertUnprocessable()->assertJsonValidationErrors('abilities');
        $root->accessToken->forceFill(['expires_at' => now()->subSecond()])->save();
        $this->bearer($token)->getJson('/api/buckets')->assertUnauthorized();
    }

    public function test_token_pagination_covers_every_credential(): void
    {
        $user = User::factory()->create();
        $login = $user->createToken('api', ['*'])->plainTextToken;
        for ($i = 0; $i < 50; $i++) {
            $user->createToken('client-'.$i, ['buckets:read'], now()->addDay());
        }
        $first = $this->bearer($login)->getJson('/api/access-tokens?status=active')->assertOk()->assertJsonPath('pagination.total', 51)->assertJsonCount(50, 'data');
        $second = $this->bearer($login)->getJson('/api/access-tokens?status=active&page=2')->assertOk()->assertJsonCount(1, 'data');
        $this->assertCount(51, array_unique(array_merge(array_column($first->json('data'), 'id'), array_column($second->json('data'), 'id'))));
    }
}
