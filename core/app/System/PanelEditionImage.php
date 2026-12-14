<?php

namespace App\System;

/**
 * The published PanelAlpha panel images, ghcr.io/panelalpha/<edition>:<tag>, and which edition an image reference
 * names. The engine-hosted panel switches only between the single-server editions.
 */
final class PanelEditionImage
{
    public const REPOSITORY = 'ghcr.io/panelalpha';

    public const COMMUNITY = 'single-server-community';

    /** The editions a panel may be switched to. */
    public const SWITCHABLE = [self::COMMUNITY, 'single-server-pro', 'single-server-business'];

    public const MULTI_SERVER = 'multi-server-business';

    /** The Community release image's own name, before the editions had theirs. */
    private const COMMUNITY_RELEASE_NAME = 'panel';

    private const TAG = '/\A[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}\z/';

    public static function reference(string $edition, string $tag): string
    {
        return self::REPOSITORY.'/'.$edition.':'.$tag;
    }

    /** The edition a reference names, or null for an image that is no published panel's. */
    public static function edition(string $reference): ?string
    {
        $repository = self::repository($reference);
        $prefix = self::REPOSITORY.'/';
        if (! str_starts_with($repository, $prefix)) {
            return null;
        }
        $name = substr($repository, strlen($prefix));
        if ($name === self::COMMUNITY_RELEASE_NAME) {
            return self::COMMUNITY;
        }

        return in_array($name, [...self::SWITCHABLE, self::MULTI_SERVER], true) ? $name : null;
    }

    /** The tag a reference names, or null for one by digest or without a tag. */
    public static function tag(string $reference): ?string
    {
        if (str_contains($reference, '@')) {
            return null;
        }
        $colon = strrpos($reference, ':');
        if ($colon === false || str_contains(substr($reference, $colon), '/')) {
            return null;
        }
        $tag = substr($reference, $colon + 1);

        return preg_match(self::TAG, $tag) === 1 ? $tag : null;
    }

    private static function repository(string $reference): string
    {
        $reference = explode('@', $reference, 2)[0];
        $tag = self::tag($reference);

        return $tag === null ? $reference : substr($reference, 0, -strlen($tag) - 1);
    }
}
