<?php

namespace Tests\Feature\Api\V1\Artworks;

use App\Features\Artworks\Models\Artwork;
use App\Features\Auth\Enums\UserRole;
use App\Features\Auth\Enums\UserStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class OneTimeMakerArtworkApprovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_active_maker_upload_publishes_without_prior_approval(): void
    {
        Storage::fake('public');

        foreach (range(1, 2) as $index) {
            $maker = User::factory()->create(['role' => UserRole::Maker, 'status' => UserStatus::Active]);
            $token = $maker->createToken('mobile', ['mobile'])->plainTextToken;
            $this->assertNull($maker->makerProfile?->artwork_approval_granted_at);

            $first = $this->withToken($token)->post('/api/v1/me/artworks', [
                'title' => 'First artwork '.$index,
                'media' => [UploadedFile::fake()->image('first.jpg')],
            ])->assertCreated()
                ->assertJsonPath('data.moderation_status', 'approved')
                ->assertJsonPath('message', 'Artwork uploaded successfully.');
            $id = (int) $first->json('data.id');

            $this->getJson('/api/v1/discovery/artworks/'.$id)->assertOk();
            $this->withToken($token)->patchJson('/api/v1/me/artworks/'.$id, [
                'title' => 'Edited artwork '.$index,
            ])->assertOk()->assertJsonPath('data.moderation_status', 'approved');

            $added = $this->withToken($token)->post('/api/v1/me/artworks/'.$id.'/media', [
                'media' => [UploadedFile::fake()->image('another.jpg')],
            ])->assertCreated()->assertJsonPath('data.moderation_status', 'approved');

            $this->withToken($token)
                ->deleteJson('/api/v1/me/artworks/'.$id.'/media/'.$added->json('data.media.0.id'))
                ->assertOk()->assertJsonPath('data.moderation_status', 'approved');
        }
    }

    public function test_rejected_artwork_requires_review_when_resubmitted_even_after_maker_approval(): void
    {
        Storage::fake('public');
        $maker = User::factory()->create(['role' => UserRole::Maker, 'status' => UserStatus::Active]);
        $maker->makerProfile()->create()->forceFill(['artwork_approval_granted_at' => now()])->save();
        $artwork = Artwork::query()->create([
            'maker_id' => $maker->id,
            'title' => 'Rejected item',
            'moderation_status' => 'rejected',
            'rejection_reason' => 'Needs changes',
            'is_visible' => true,
            'sort_order' => 0,
        ]);
        $token = $maker->createToken('mobile', ['mobile'])->plainTextToken;

        $this->withToken($token)->patchJson('/api/v1/me/artworks/'.$artwork->id, [
            'title' => 'Reworked item',
        ])->assertOk()->assertJsonPath('data.moderation_status', 'pending')
            ->assertJsonPath('data.rejection_reason', null);

        $this->withToken($token)->patchJson('/api/v1/me/artworks/'.$artwork->id, [
            'title' => 'Second edit while pending',
        ])->assertOk()->assertJsonPath('data.moderation_status', 'pending');
    }
}
