<?php

namespace Tests\Feature\Api\V1\Discovery;

use App\Features\Artworks\Models\Artwork;
use App\Features\Auth\Enums\UserRole;
use App\Features\Auth\Enums\UserStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class DiscoveryConfiguredGalleryTest extends TestCase
{
    use RefreshDatabase;

    private function maker(): User
    {
        return User::factory()->create([
            'role' => UserRole::Maker,
            'status' => UserStatus::Active,
        ]);
    }

    private function artwork(User $maker, string $title, ?string $fingerprint = null): Artwork
    {
        $artwork = $maker->artworks()->create([
            'title' => $title,
            'moderation_status' => 'approved',
            'is_visible' => true,
            'sort_order' => 0,
        ]);

        $artwork->media()->create([
            'kind' => 'image',
            'disk' => 'public',
            'path' => 'artworks/'.$artwork->id.'/cover.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => 100,
            'content_sha256' => $fingerprint,
            'is_primary' => true,
        ]);

        return $artwork;
    }

    public function test_distinct_slots_form_one_gallery_before_pagination_and_keep_independent_artworks(): void
    {
        $maker = $this->maker();
        $other = $this->maker();
        $profile = $maker->makerProfile()->create([]);
        $otherProfile = $other->makerProfile()->create([]);

        // Create out of slot order: the cover must follow slot, not artwork ID.
        $four = $this->artwork($maker, 'Content four', hash('sha256', 'four'));
        $two = $this->artwork($maker, 'Content two', hash('sha256', 'two'));
        $three = $this->artwork($maker, 'Content three', hash('sha256', 'three'));
        $independent = $this->artwork($maker, 'Independent work', hash('sha256', 'independent'));
        $duplicate = $this->artwork($maker, 'Duplicate cover', hash('sha256', 'two'));
        $otherCover = $this->artwork($other, 'Other content three', hash('sha256', 'two'));
        $otherFour = $this->artwork($other, 'Other content four');

        foreach ([2 => $two, 3 => $three, 4 => $four] as $slot => $artwork) {
            $profile->artworkSlots()->create(['slot' => $slot, 'artwork_id' => $artwork->id]);
        }
        $otherProfile->artworkSlots()->create(['slot' => 3, 'artwork_id' => $otherCover->id]);
        $otherProfile->artworkSlots()->create(['slot' => 4, 'artwork_id' => $otherFour->id]);

        $url = '/api/v1/discovery/artworks';
        $response = $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 3);
        $this->assertEqualsCanonicalizing(
            [$two->id, $independent->id, $otherCover->id],
            array_column($response->json('data'), 'id'),
        );

        $pageOne = $this->getJson($url.'?per_page=2')
            ->assertOk()->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 2);
        $pageTwo = $this->getJson($url.'?per_page=2&page=2')
            ->assertOk()->assertJsonPath('meta.total', 3);
        $this->assertEqualsCanonicalizing(
            [$two->id, $independent->id, $otherCover->id],
            array_merge(array_column($pageOne->json('data'), 'id'), array_column($pageTwo->json('data'), 'id')),
        );

        $this->getJson($url.'/'.$two->id)->assertOk()
            ->assertJsonCount(3, 'data.art_display_artworks')
            ->assertJsonPath('data.art_display_artworks.0.artwork.id', $two->id)
            ->assertJsonPath('data.art_display_artworks.1.artwork.id', $three->id)
            ->assertJsonPath('data.art_display_artworks.2.artwork.id', $four->id);

        $this->getJson($url.'?search=Content%20four')->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonFragment(['id' => $four->id])
            ->assertJsonFragment(['id' => $otherFour->id]);

        $this->assertDatabaseCount('artworks', 7);
        $this->assertDatabaseCount('maker_profile_artwork_slots', 5);
        $this->assertDatabaseHas('artworks', ['id' => $duplicate->id]);
    }

    public function test_public_gallery_falls_back_to_approved_slot_and_owner_can_view_private_slots(): void
    {
        $maker = $this->maker();
        $profile = $maker->makerProfile()->create([]);
        $two = $this->artwork($maker, 'Pending content two');
        $three = $this->artwork($maker, 'Public content three');
        $four = $this->artwork($maker, 'Hidden content four');
        $two->update(['moderation_status' => 'pending']);
        $four->update(['is_visible' => false]);

        foreach ([2 => $two, 3 => $three, 4 => $four] as $slot => $artwork) {
            $profile->artworkSlots()->create(['slot' => $slot, 'artwork_id' => $artwork->id]);
        }

        $url = '/api/v1/discovery/artworks';
        $this->getJson($url)->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $three->id);
        $this->getJson($url.'/'.$three->id)->assertOk()
            ->assertJsonCount(1, 'data.art_display_artworks')
            ->assertJsonPath('data.art_display_artworks.0.artwork.id', $three->id);
        $this->getJson($url.'/'.$two->id)->assertNotFound();

        $token = $maker->createToken('mobile', ['mobile'])->plainTextToken;
        $this->withToken($token)->getJson($url.'?include_owned=1')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $two->id);
        $this->withToken($token)->getJson($url.'/'.$two->id)->assertOk()
            ->assertJsonCount(3, 'data.art_display_artworks')
            ->assertJsonPath('data.art_display_artworks.0.artwork.id', $two->id)
            ->assertJsonPath('data.art_display_artworks.2.artwork.id', $four->id);
    }
}
