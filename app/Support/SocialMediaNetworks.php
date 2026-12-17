<?php

namespace App\Support;

/**
 * The social networks a store can link to (Storefront > Social media links),
 * in the order BigCommerce lists them under "Available networks".
 *
 * The keys are stored in social_media_links.network; do not rename them.
 */
final class SocialMediaNetworks
{
    /** At most this many links are live on the storefront (BigCommerce: "Maximum 6 icons"). */
    public const MAX_LIVE = 6;

    /** network key => display name */
    public const ALL = [
        'twitter'     => 'Twitter',
        'facebook'    => 'Facebook',
        'pinterest'   => 'Pinterest',
        'youtube'     => 'YouTube',
        'instagram'   => 'Instagram',
        'linkedin'    => 'LinkedIn',
        'tumblr'      => 'Tumblr',
        'stumbleupon' => 'StumbleUpon',
        'rss'         => 'RSS',
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    public static function name(string $network): string
    {
        return self::ALL[$network] ?? $network;
    }

    /** Catalog position of a network, used to order the available (not live) links. */
    public static function sortIndex(string $network): int
    {
        $index = array_search($network, self::keys(), true);

        return $index === false ? PHP_INT_MAX : $index;
    }
}
