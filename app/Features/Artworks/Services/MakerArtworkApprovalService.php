<?php

namespace App\Features\Artworks\Services;

use App\Features\Artworks\Enums\ArtworkModerationStatus;
use App\Features\Artworks\Models\Artwork;
use App\Models\User;

final class MakerArtworkApprovalService
{
    public function statusForNewArtwork(User $maker): ArtworkModerationStatus
    {
        // Active Maker uploads publish immediately; admin moderation remains available.
        return ArtworkModerationStatus::Approved;
    }

    public function statusForEditedArtwork(Artwork $artwork): ArtworkModerationStatus
    {
        // An edit must not bypass an individual admin rejection or an existing
        // pending review. Approved artwork remains approved.
        if ($artwork->moderation_status === ArtworkModerationStatus::Rejected
            || $artwork->moderation_status === ArtworkModerationStatus::Pending) {
            return ArtworkModerationStatus::Pending;
        }

        return ArtworkModerationStatus::Approved;
    }
}
