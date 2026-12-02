<?php

namespace App\Features\Discovery\Services;

use App\Features\Artworks\Enums\ArtworkModerationStatus;
use App\Features\Artworks\Models\Artwork;
use App\Features\Auth\Enums\UserRole;
use App\Features\Auth\Enums\UserStatus;
use App\Features\Discovery\Data\LocationMatch;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class ArtworkDiscoveryService
{
    public function __construct(
        private readonly LocationMatchService $locationMatches,
        private readonly ShowStatusFilterService $showStatuses,
    ) {}

    /**
     * @param array<string, mixed> $filters
     * @return LengthAwarePaginator<int, Artwork>
     */
    public function paginate(array $filters, ?User $viewer = null): LengthAwarePaginator
    {
        $locationMatch = $this->locationMatches->match($filters);
        $owner = ! empty($filters['include_owned']) && $viewer?->hasRole(UserRole::Maker) && $viewer->isActive()
            ? $viewer
            : null;
        $query = $this->publicArtworkQuery($owner);

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $this->applySearch($query, $search);
        }

        if (! empty($filters['type_ids'])) {
            $query->whereIn('artwork_type_id', array_map('intval', (array) $filters['type_ids']));
        }
        if (! empty($filters['style_ids'])) {
            $query->whereIn('artwork_style_id', array_map('intval', (array) $filters['style_ids']));
        }

        $statuses = array_values((array) ($filters['show_statuses'] ?? []));
        if ($statuses !== []) {
            $showStatuses = $this->showStatuses;
            $query->whereHas('shows', static function (Builder $showQuery) use ($statuses, $showStatuses): void {
                $showQuery->where('is_visible', true);
                $showStatuses->apply($showQuery, $statuses);
            });
        }

        $this->applyLocationMatch($query, $locationMatch);
        $this->collapseConfiguredGalleries($query);
        $this->collapseIdenticalPrimaryMedia($query);

        $perPage = min(max((int) ($filters['per_page'] ?? 24), 1), 50);
        $paginator = $query
            ->orderBy('sort_order')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        $this->attachDistances($paginator->getCollection(), $locationMatch);

        return $paginator;
    }

    /**
     * Content 2–4 belong to one Maker Info gallery, not three independent tiles.
     * Pick the lowest eligible slot after visibility and search filters, before
     * pagination. Keep artwork that is not assigned to a gallery independent.
     *
     * @param  Builder<Artwork>  $query
     */
    private function collapseConfiguredGalleries(Builder $query): void
    {
        $eligibleArtworks = (clone $query)->toBase()
            ->select('artworks.id', 'artworks.maker_id');

        $covers = DB::table('maker_profile_artwork_slots as slots')
            ->join('maker_profiles as profiles', 'profiles.id', '=', 'slots.maker_profile_id')
            ->joinSub($eligibleArtworks, 'eligible', static function (JoinClause $join): void {
                $join->on('eligible.id', '=', 'slots.artwork_id')
                    ->on('eligible.maker_id', '=', 'profiles.user_id');
            })
            ->whereBetween('slots.slot', [2, 4])
            ->select('slots.maker_profile_id')
            ->selectRaw('MIN(slots.slot) as cover_slot')
            ->groupBy('slots.maker_profile_id');

        $otherSlots = DB::table('maker_profile_artwork_slots as slots')
            ->joinSub($covers, 'covers', static function (JoinClause $join): void {
                $join->on('covers.maker_profile_id', '=', 'slots.maker_profile_id')
                    ->on('slots.slot', '>', 'covers.cover_slot');
            })
            ->join('maker_profiles as profiles', 'profiles.id', '=', 'slots.maker_profile_id')
            ->join('artworks as slot_artwork', static function (JoinClause $join): void {
                $join->on('slot_artwork.id', '=', 'slots.artwork_id')
                    ->on('slot_artwork.maker_id', '=', 'profiles.user_id');
            })
            ->whereBetween('slots.slot', [2, 4])
            ->select('slots.artwork_id');

        $query->whereNotIn('artworks.id', $otherSlots);
    }

    /**
     * Keep one tile per Maker and identical primary file. Build the groups from
     * eligible, filtered artwork only, so a private or nonmatching duplicate
     * cannot hide an otherwise visible tile. Unfingerprinted artwork stays unique.
     *
     * @param  Builder<Artwork>  $query
     */
    private function collapseIdenticalPrimaryMedia(Builder $query): void
    {
        $gallerySlots = DB::table('maker_profile_artwork_slots as slots')
            ->join('maker_profiles as profiles', 'profiles.id', '=', 'slots.maker_profile_id')
            ->whereBetween('slots.slot', [2, 4])
            ->select('slots.artwork_id', 'profiles.user_id as owner_id');

        $representatives = (clone $query)->toBase()
            ->leftJoinSub($gallerySlots, 'discovery_gallery_slots', static function (JoinClause $join): void {
                $join->on('discovery_gallery_slots.artwork_id', '=', 'artworks.id')
                    ->on('discovery_gallery_slots.owner_id', '=', 'artworks.maker_id');
            })
            ->leftJoin('artwork_media as discovery_primary_media', static function (JoinClause $join): void {
                $join->on('discovery_primary_media.artwork_id', '=', 'artworks.id')
                    ->where('discovery_primary_media.is_primary', true);
            })
            ->select([])
            ->selectRaw('COALESCE(MAX(CASE WHEN discovery_gallery_slots.artwork_id IS NOT NULL THEN artworks.id END), MAX(artworks.id))')
            ->groupBy('artworks.maker_id', 'discovery_primary_media.content_sha256')
            ->groupByRaw('CASE WHEN discovery_primary_media.content_sha256 IS NULL THEN artworks.id ELSE NULL END');

        $query->whereIn('artworks.id', $representatives);
    }

    /** @return Builder<Artwork> */
    private function publicArtworkQuery(?User $owner = null): Builder
    {
        return Artwork::query()
            ->where(static function (Builder $visibility) use ($owner): void {
                $visibility->where(static function (Builder $public): void {
                    $public
                        ->where('moderation_status', ArtworkModerationStatus::Approved->value)
                        ->where('is_visible', true)
                        ->whereHas('maker', static function (Builder $makerQuery): void {
                            $makerQuery
                                ->where('role', UserRole::Maker->value)
                                ->where('status', UserStatus::Active->value)
                                ->where(static function ($profileVisibility): void {
                                    $profileVisibility
                                        ->whereDoesntHave('makerProfile')
                                        ->orWhereHas('makerProfile', static function ($profile): void {
                                            $profile->where('is_hidden', false);
                                        });
                                });
                        });
                });

                // Only the authenticated active Maker can see their own
                // pending/hidden artworks. Public moderation is unchanged.
                if ($owner !== null) {
                    $visibility->orWhere('maker_id', $owner->id);
                }
            })
            ->with([
                'maker' => static function ($makerQuery): void {
                    $makerQuery
                        ->select(['id', 'name', 'role', 'status', 'created_at'])
                        ->with(['makerProfile.location'])
                        ->withCount(['savedByAppreciators as saves_count'])
                        ->withExists([
                            'shows as has_visible_current_or_upcoming_show' => static function (Builder $shows): void {
                                $shows->where('is_visible', true)->currentOrUpcoming();
                            },
                        ]);
                },
                'type:id,name,slug,is_active',
                'style:id,name,slug,is_active',
                'location',
                'primaryMedia',
            ]);
    }

    /** @param Builder<Artwork> $query */
    private function applySearch(Builder $query, string $search): void
    {
        $like = '%'.$search.'%';

        $query->where(function (Builder $searchQuery) use ($like): void {
            $searchQuery
                ->where('title', 'like', $like)
                ->orWhere('description', 'like', $like)
                ->orWhere('location_text', 'like', $like)
                ->orWhereHas('maker', static function (Builder $makerQuery) use ($like): void {
                    $makerQuery->where('name', 'like', $like)
                        ->orWhereHas('makerProfile', static function (Builder $profileQuery) use ($like): void {
                            $profileQuery
                                ->where('bio', 'like', $like)
                                ->orWhere('location_text', 'like', $like);
                        });
                })
                ->orWhereHas('shows', static function (Builder $showQuery) use ($like): void {
                    $showQuery->where('is_visible', true)
                        ->where(function (Builder $showText) use ($like): void {
                            $showText
                                ->where('name', 'like', $like)
                                ->orWhere('description', 'like', $like)
                                ->orWhere('location_text', 'like', $like);
                        });
                });
        });
    }

    /** @param Builder<Artwork> $query */
    private function applyLocationMatch(Builder $query, ?LocationMatch $match): void
    {
        if ($match === null) {
            return;
        }

        if ($match->ids === []) {
            $query->whereRaw('1 = 0');
            return;
        }

        $ids = $match->ids;
        $query->where(function (Builder $locationQuery) use ($ids): void {
            $locationQuery
                ->whereIn('location_id', $ids)
                ->orWhere(function (Builder $makerFallback) use ($ids): void {
                    $makerFallback->whereNull('location_id')
                        ->whereHas('maker.makerProfile', static function (Builder $profileQuery) use ($ids): void {
                            $profileQuery->whereIn('location_id', $ids);
                        });
                });
        });
    }

    private function attachDistances($artworks, ?LocationMatch $match): void
    {
        if ($match === null || $match->distancesById === []) {
            return;
        }

        foreach ($artworks as $artwork) {
            $locationId = $artwork->location_id
                ? (int) $artwork->location_id
                : ($artwork->maker?->makerProfile?->location_id ? (int) $artwork->maker->makerProfile->location_id : null);
            $artwork->setAttribute('distance_km', $match->distanceFor($locationId));
        }
    }
}
