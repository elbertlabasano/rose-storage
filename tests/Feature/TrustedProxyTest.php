<?php

namespace Tests\Feature;

use App\Models\StoredObject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TrustedProxyTest extends TestCase
{
    use RefreshDatabase;

    private function object(): StoredObject
    {
        Storage::fake('local');
        config(['app.url' => 'https://storage.example.test', 'trustedproxy.proxies' => ['127.0.0.1', '::1']]);
        $user = User::factory()->create();
        $bucket = $user->buckets()->create(['name' => 'private-documents']);
        $this->withToken($user->createToken('integration', ['objects:read'])->plainTextToken);
        Storage::disk('local')->put('proxy-test.txt', 'private document');

        return $bucket->objects()->create([
            'user_id' => $user->id, 'key' => 'proxy-test.txt', 'original_name' => 'document.txt',
            'mime_type' => 'text/plain', 'size' => strlen('private document'),
            'checksum' => hash('sha256', 'private document'), 'disk' => 'local', 'visibility' => 'private',
        ]);
    }

    public function test_trusted_https_proxy_generates_a_valid_https_private_download_link(): void
    {
        $object = $this->object();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('X-Forwarded-Proto', 'https');
        $url = $this->postJson('http://storage.example.test/api/objects/'.$object->id.'/private-url', ['expires_in' => 300])
            ->assertOk()->json('url');
        $this->assertStringStartsWith('https://storage.example.test/api/objects/', $url);
        // The browser uses HTTPS; the proxy forwards the identical path/query over HTTP.
        $transportUrl = preg_replace('/^https:/', 'http:', $url);
        $this->withoutHeader('Authorization');
        $this->app['auth']->forgetGuards();
        $this->get($transportUrl)->assertOk()->assertStreamedContent('private document');
        $this->get($transportUrl.'&tampered=true')->assertForbidden();
        $this->travel(301)->seconds();
        $this->get($transportUrl)->assertForbidden();
    }

    public function test_https_app_url_alone_does_not_override_direct_local_http(): void
    {
        $object = $this->object();
        $url = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->postJson('http://storage.example.test/api/objects/'.$object->id.'/private-url')
            ->assertOk()->json('url');
        $this->assertStringStartsWith('http://storage.example.test/api/objects/', $url);
        $this->get($url)->assertOk();
    }

    public function test_untrusted_clients_cannot_spoof_the_forwarded_scheme_or_host(): void
    {
        $object = $this->object();
        $url = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.42'])
            ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'attacker.example'])
            ->postJson('http://storage.example.test/api/objects/'.$object->id.'/private-url')
            ->assertOk()->json('url');
        $this->assertStringStartsWith('http://storage.example.test/api/objects/', $url);
    }

    public function test_trusted_proxy_cannot_override_the_host_or_port_using_forwarded_headers(): void
    {
        $object = $this->object();
        $url = $this->withServerVariables(['REMOTE_ADDR' => '::1'])
            ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'attacker.example', 'X-Forwarded-Port' => '81'])
            ->postJson('http://storage.example.test/api/objects/'.$object->id.'/private-url')
            ->assertOk()->json('url');
        $this->assertStringStartsWith('https://storage.example.test/api/objects/', $url);
    }

    public function test_a_configured_proxy_cidr_is_used_at_request_time(): void
    {
        $object = $this->object();
        config(['trustedproxy.proxies' => ['10.20.0.0/24']]);
        $url = $this->withServerVariables(['REMOTE_ADDR' => '10.20.0.7'])
            ->withHeader('X-Forwarded-Proto', 'https')
            ->postJson('http://storage.example.test/api/objects/'.$object->id.'/private-url')
            ->assertOk()->json('url');
        $this->assertStringStartsWith('https://storage.example.test/api/objects/', $url);
    }
}
