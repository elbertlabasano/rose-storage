<?php

namespace Tests\Feature;

use App\Models\StoredObject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PublicImageTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aP1sAAAAASUVORK5CYII=';

    private function upload(string $bucketName = 'product-photos', string $visibility = 'public'): array
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $bucket = $user->buckets()->create(['name' => $bucketName]);
        $token = $user->createToken('api', ['*'])->plainTextToken;
        // The URL suffix must come from detected contents, not this client filename.
        $path = tempnam(sys_get_temp_dir(), 'rose-image-');
        file_put_contents($path, base64_decode(self::PNG));
        try {
            $upload = $this->withToken($token)->post('/api/buckets/'.$bucket->id.'/objects', [
                'file' => new UploadedFile($path, 'photo.jpg', null, null, true),
                'visibility' => $visibility,
            ])->assertCreated();
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }

        return [$user, $bucket, $upload->json('data'), $token];
    }

    public function test_upload_metadata_and_listing_return_the_same_bucket_image_url(): void
    {
        [$user, $bucket, $image] = $this->upload('product.photos');
        $expected = url('/images/product.photos/'.$image['id'].'.png');
        $this->assertSame($expected, $image['public_url']);
        $this->getJson('/api/objects/'.$image['id'])->assertOk()->assertJsonPath('data.public_url', $expected);
        $this->getJson('/api/buckets/'.$bucket->id)->assertOk()->assertJsonPath('data.objects.0.public_url', $expected);
        $this->withoutHeader('Authorization');
        $this->app['auth']->forgetGuards();
        $this->get($expected)->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Content-Disposition', 'inline; filename="photo.jpg"')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeaderMissing('Location')->assertHeaderMissing('Set-Cookie')
            ->assertStreamedContent(base64_decode(self::PNG));
        $this->head($expected)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get('/api/objects/'.$image['id'].'/public')->assertOk()->assertStreamedContent(base64_decode(self::PNG));
    }

    public function test_private_images_are_hidden_and_visibility_changes_take_effect_on_both_urls(): void
    {
        [$user, $bucket, $image] = $this->upload(visibility: 'private');
        $path = '/images/product-photos/'.$image['id'].'.png';
        $this->assertNull($image['public_url']);
        $this->get($path)->assertNotFound();
        $this->patchJson('/api/objects/'.$image['id'].'/visibility', ['visibility' => 'public'])
            ->assertOk()->assertJsonPath('data.public_url', url($path));
        $this->get($path)->assertOk();
        $this->patchJson('/api/objects/'.$image['id'].'/visibility', ['visibility' => 'private'])
            ->assertOk()->assertJsonPath('data.public_url', null);
        $this->get($path)->assertNotFound();
        $this->get('/api/objects/'.$image['id'].'/public')->assertNotFound();
    }

    public function test_wrong_bucket_extension_and_deleted_images_return_not_found(): void
    {
        [$user, $bucket, $image] = $this->upload();
        $this->get('/images/other-bucket/'.$image['id'].'.png')->assertNotFound();
        $this->get('/images/product-photos/'.$image['id'].'.jpg')->assertNotFound();
        $this->get('/images/product-photos/'.$image['id'].'.svg')->assertNotFound();
        $this->get('/images/product-photos/not-a-uuid.png')->assertNotFound();
        $this->deleteJson('/api/objects/'.$image['id'])->assertOk();
        $this->get($image['public_url'])->assertNotFound();
    }

    public function test_repeated_bucket_names_across_users_do_not_mix_up_images(): void
    {
        [$user, $bucket, $image] = $this->upload();
        $other = User::factory()->create();
        $otherBucket = $other->buckets()->create(['name' => $bucket->name]);
        $object = $otherBucket->objects()->create([
            'user_id' => $other->id, 'key' => 'other/image.png', 'original_name' => 'other.png',
            'mime_type' => 'image/png', 'size' => strlen('other image'), 'checksum' => hash('sha256', 'other image'),
            'disk' => 'local', 'visibility' => 'public',
        ]);
        Storage::disk('local')->put($object->key, 'other image');
        $this->withoutHeader('Authorization');
        $this->app['auth']->forgetGuards();
        $this->get($object->publicUrl())->assertOk()->assertStreamedContent('other image');
        $this->get($image['public_url'])->assertOk()->assertStreamedContent(base64_decode(self::PNG));
    }

    public function test_non_image_files_keep_the_existing_public_url(): void
    {
        [$user, $bucket, $image] = $this->upload();
        $object = StoredObject::findOrFail($image['id']);
        $object->update(['mime_type' => 'text/plain']);
        $this->getJson('/api/objects/'.$object->id)->assertOk()
            ->assertJsonPath('data.public_url', url('/api/objects/'.$object->id.'/public'));
        $this->get($image['public_url'])->assertNotFound();
        $this->get('/api/objects/'.$object->id.'/public')->assertOk();
    }
}
