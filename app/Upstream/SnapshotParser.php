<?php

namespace App\Upstream;

use Carbon\CarbonImmutable;
use Throwable;

/** Turns decoded JSON into a ProfileSnapshot, or throws. It never fills in a default for required data. */
class SnapshotParser
{
    private const STRINGS = [
        'name' => 'name', 'about' => 'about', 'avatar' => 'avatar_url',
        'header' => 'header_url', 'location' => 'location', 'website' => 'website',
    ];

    private const COUNTS = [
        'id' => 'upstream_id', 'postsCount' => 'posts_count', 'photosCount' => 'photos_count',
        'videosCount' => 'videos_count', 'subscribersCount' => 'subscribers_count',
    ];

    private const DATES = ['joinDate' => 'joined_at', 'lastSeen' => 'last_seen_at'];

    /** Public extras kept as JSON. Viewer-relative flags and inferred data (e.g. gender) are left out. */
    private const DETAILS = [
        'audiosCount', 'mediasCount', 'archivedPostsCount', 'favoritesCount', 'firstPublishedPostDate', 'wishlist',
        'avatarThumbs', 'headerThumbs', 'headerSize', 'tipsEnabled', 'tipsMin', 'tipsMax', 'hasStories', 'hasStream',
        'hasLinks', 'hasPinnedPosts', 'isPerformer', 'isRealPerformer', 'isAdultContent', 'isPrivateRestriction',
        'showSubscribersCount', 'showMediaCount',
    ];

    /** Accepts {likes, revision} and {profile: {likes}, revision}. */
    public function generic(mixed $json, string $username): ProfileSnapshot
    {
        $root = $this->object($json, 'response');
        $profile = $root;

        if (array_key_exists('profile', $root)) {
            $profile = $this->object($root['profile'], 'profile');

            if (array_key_exists('likes', $root) && $root['likes'] !== ($profile['likes'] ?? null)) {
                throw UpstreamFailure::invalid('response has two conflicting likes values');
            }
        }

        $revision = $root['revision'] ?? null;
        if (! is_int($revision) || $revision < 1) {
            throw UpstreamFailure::invalid('revision is missing or not a positive integer');
        }

        return $this->build($profile, 'likes', $revision, $username);
    }

    /**
     * Accepts OnlyFansAPI's {data: {favoritedCount, ...}, _meta: ...}. That API has no revision, so the caller
     * supplies one (the time the request started).
     */
    public function onlyFansApi(mixed $json, string $username, int $revision): ProfileSnapshot
    {
        $profile = $this->object($this->object($json, 'response')['data'] ?? null, 'data');

        if (! is_string($profile['username'] ?? null)) {
            throw UpstreamFailure::invalid('username is missing');
        }

        return $this->build($profile, 'favoritedCount', $revision, $username);
    }

    private function build(array $profile, string $likesKey, int $revision, string $username): ProfileSnapshot
    {
        if (! array_key_exists($likesKey, $profile)) {
            throw UpstreamFailure::invalid("{$likesKey} is missing");
        }

        // is_int is deliberate: null, "121000", 1.5, true and integers too big for PHP all fail.
        if (! is_int($profile[$likesKey]) || $profile[$likesKey] < 0) {
            throw UpstreamFailure::invalid("{$likesKey} is not a non-negative integer");
        }

        if (isset($profile['username'])
            && (! is_string($profile['username']) || strcasecmp($profile['username'], $username) !== 0)) {
            throw UpstreamFailure::invalid('response is for a different username');
        }

        return new ProfileSnapshot($profile[$likesKey], $revision, $this->optional($profile));
    }

    /**
     * Optional fields that are absent or have the wrong type are left out, so the stored value survives.
     * An explicit null does clear the stored value (for example, a removed location).
     *
     * @return array<string, mixed>
     */
    private function optional(array $profile): array
    {
        $fields = [];

        foreach (self::STRINGS as $key => $column) {
            if (array_key_exists($key, $profile) && ($profile[$key] === null || is_string($profile[$key]))) {
                $fields[$column] = $profile[$key];
            }
        }

        foreach (self::COUNTS as $key => $column) {
            $value = $profile[$key] ?? null;
            if ((is_int($value) && $value >= 0) || (is_string($value) && ctype_digit($value))) {
                $fields[$column] = (int) $value; // the provider documents subscribersCount as a string
            }
        }

        foreach (self::DATES as $key => $column) {
            if (is_string($profile[$key] ?? null)) {
                try {
                    $fields[$column] = CarbonImmutable::parse($profile[$key])->utc();
                } catch (Throwable) {
                    // An unreadable optional date is not worth rejecting the profile for.
                }
            }
        }

        $price = $profile['subscribePrice'] ?? null;
        if ((is_int($price) || is_float($price)) && $price >= 0) {
            $fields['subscribe_price'] = $price;
        }

        if (is_bool($profile['isVerified'] ?? null)) {
            $fields['is_verified'] = $profile['isVerified'];
        }

        if ($details = array_intersect_key($profile, array_flip(self::DETAILS))) {
            $fields['details'] = json_encode($details, JSON_THROW_ON_ERROR);
        }

        return $fields;
    }

    /** @return array<string, mixed> */
    private function object(mixed $value, string $label): array
    {
        if (! is_array($value) || $value === [] || array_is_list($value)) {
            throw UpstreamFailure::invalid("{$label} is not a JSON object");
        }

        return $value;
    }
}
