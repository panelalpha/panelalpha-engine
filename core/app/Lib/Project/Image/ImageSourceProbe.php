<?php

namespace App\Lib\Project\Image;

use App\Exceptions\ProblemException;
use App\Lib\Deploy\Registry\ImageLookup;

/**
 * What the registry's answer means for a create, before anything is provisioned: a missing, refused or foreign-platform
 * image is refused, and a web project needs a port, given or the one the image exposes. A registry that could not be
 * asked refuses nothing; the pull is then the check.
 */
final class ImageSourceProbe
{
    /**
     * @throws ProblemException
     */
    public static function completed(ImageSource $source, ImageLookup $lookup, bool $worker, bool $loggedIn): ImageSource
    {
        self::refuseUnusable($source, $lookup, $loggedIn);
        $completed = $lookup->isFound() ? $source->completedWith($lookup->ports, $lookup->volumes) : $source;
        if (! $worker && $completed->port === null) {
            throw ProblemException::one('source.port', 'source_port_required', self::portMessage($source, $lookup));
        }

        return $completed;
    }

    /** @throws ProblemException */
    private static function refuseUnusable(ImageSource $source, ImageLookup $lookup, bool $loggedIn): void
    {
        $registry = $source->reference()->registry;
        $message = match ($lookup->status) {
            ImageLookup::NOT_FOUND => "{$registry} has no image {$source->image}.",
            ImageLookup::DENIED => $loggedIn
                ? "{$registry} refused the login for {$source->image}, or the image does not exist."
                : "{$source->image} is private or does not exist on {$registry}. For a private image, send source.auth "
                    .'{"type": "token", "username": "...", "token": "vault:<key>"} with a token that may pull it.',
            ImageLookup::NO_PLATFORM => "{$source->image} is not published for this server's platform ({$lookup->detail}).",
            default => null,
        };
        if ($message !== null) {
            throw ProblemException::one('source.image', 'source_image_'.$lookup->status, $message);
        }
    }

    private static function portMessage(ImageSource $source, ImageLookup $lookup): string
    {
        return match (true) {
            ! $lookup->isFound() => "The registry of {$source->image} could not be asked which port it answers on"
                .($lookup->detail !== '' ? " ({$lookup->detail})" : '').'; send source.port.',
            $lookup->ports === [] => "{$source->image} exposes no port; send source.port, the port the application listens on.",
            default => "{$source->image} exposes ports ".implode(', ', $lookup->ports).'; send source.port, the one the application answers HTTP on.',
        };
    }
}
