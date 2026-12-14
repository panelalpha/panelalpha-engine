<?php

namespace App\Integrations\Monitoring;

use App\Integrations\Tunnels\PanelAlphaConnect;
use App\Lib\Apis\PanelAlpha;

/**
 * PanelAlpha Monitoring: where an engine reports what it did (deploy reports, recovered signals, bug reports).
 * Separate from {@see PanelAlphaConnect}, which the engine calls to get something done: the two are deployed
 * and reached apart, and an install may have one without the other.
 *
 * An empty value means "report nowhere": it yields an empty string, which every caller checks, rather than a
 * relative URL that would post telemetry to whatever host it resolved to.
 */
final class PanelAlphaMonitoring
{
    /** The configured host without its trailing slash, or '' when unset. */
    public static function base(): string
    {
        return rtrim(trim((string) config('monitoring.url', '')), '/');
    }

    /** `{monitoring}/{path}`, or '' when nothing is configured. */
    public static function url(string $path): string
    {
        return PanelAlpha::url(self::base(), $path);
    }
}
