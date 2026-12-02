<?php

namespace Tests\Feature\Api\V1\Discovery;

use App\Features\Artworks\Models\Artwork;
use App\Features\Auth\Enums\UserRole;
use App\Features\Auth\Enums\UserStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class DiscoveryDuplicateMediaTest extends TestCase
{
    use RefreshDatabase;

    public function test_identical_uploads_keep_separate_artworks_but_share_one_discovery_tile(): void
    {
        Storage::fake('public');
        $maker = User::factory()->create(['role' => UserRole::Maker, 'status' => UserStatus::Active]);
        $other = User::factory()->create(['role' => UserRole::Maker, 'status' => UserStatus::Active]);
        $token = $maker->createToken('mobile', ['mobile'])->plainTextToken;
        $otherToken = $other->createToken('mobile', ['mobile'])->plainTextToken;
        $original = UploadedFile::fake()->image('original.jpg', 80, 60);
        $bytes = file_get_contents($original->getRealPath());

        $upload = function (string $token, string $title, string $content): Artwork {
            $id = $this->withToken($token)->post('/api/v1/me/artworks', [
                'title' => $title,
                'media' => [UploadedFile::fake()->createWithContent('upload.jpg', $content)],
            ])->assertCreated()->json('data.id');

            return Artwork::query()->findOrFail($id);
        };

        $first = $upload($token, 'First slot', $bytes);
        $second = $upload($token, 'Second slot', $bytes);
        $third = $upload($token, 'Third slot', $bytes);
        $differentFile = UploadedFile::fake()->image('different.jpg', 90, 70);
        $different = $upload($token, 'Different artwork', file_get_contents($differentFile->getRealPath()));
        $otherArtwork = $upload($otherToken, 'Another maker', $bytes);
        Artwork::query()->whereIn('id', [$first->id, $second->id, $different->id, $otherArtwork->id])
            ->update(['moderation_status' => 'approved']);
        $third->update(['moderation_status' => 'pending']);

        $this->assertDatabaseCount('artworks', 5);
        $this->assertSame(hash('sha256', $bytes), $first->primaryMedia->content_sha256);
        $this->assertSame($first->primaryMedia->content_sha256, $third->primaryMedia->content_sha256);

        $url = '/api/v1/discovery/artworks';
        $response = $this->withToken($otherToken)->getJson($url)->assertOk()->assertJsonPath('meta.total', 3);
        $this->assertEqualsCanonicalizing(
            [$second->id, $different->id, $otherArtwork->id],
            array_column($response->json('data'), 'id'),
        );

        $response = $this->withToken($token)->getJson($url.'?include_owned=1')
            ->assertOk()->assertJsonPath('meta.total', 3);
        $this->assertEqualsCanonicalizing(
            [$third->id, $different->id, $otherArtwork->id],
            array_column($response->json('data'), 'id'),
        );

        // Deduplicate before pagination, not just the current page.
        $pageOne = $this->withToken($token)->getJson($url.'?include_owned=1&per_page=2')
            ->assertOk()->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 2);
        $pageTwo = $this->withToken($token)->getJson($url.'?include_owned=1&per_page=2&page=2')
            ->assertOk()->assertJsonPath('meta.total', 3);
        $this->assertEqualsCanonicalizing(
            [$third->id, $different->id, $otherArtwork->id],
            array_merge(array_column($pageOne->json('data'), 'id'), array_column($pageTwo->json('data'), 'id')),
        );

        // A matching older slot remains visible when a newer duplicate does not match.
        $this->withToken($token)->getJson($url.'?include_owned=1&search=First%20slot')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $first->id);
    }
}
