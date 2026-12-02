<?php

namespace App\Lib\Project\Image;

use App\Lib\Project\ArchiveDrop;
use App\Models\User;
use App\System\Privileged\Exchange;

/**
 * An image source made the archive an archive deploy imports: a zip holding only its compose file, put into
 * ~/project, which the import replaces with the archive's own tree.
 */
class ImageArchive
{
    private const NAME = 'image.zip';

    public function __construct(private readonly ArchiveDrop $drop) {}

    /** @return string the archive's path in the project, as an archive deploy takes it */
    public function put(User $user, ImageSource $source): string
    {
        $zip = Exchange::file('pa-image-');
        try {
            self::write($zip, ImageCompose::render($source));

            return $this->drop->put($user, $zip, self::NAME, ArchiveDrop::PROJECT_DIR);
        } finally {
            @unlink($zip);
        }
    }

    private static function write(string $path, string $compose): void
    {
        $zip = new \ZipArchive;
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true
            || ! $zip->addFromString(ImageCompose::FILE, $compose) || ! $zip->close()) {
            throw new \RuntimeException('Could not write the compose file of the image source.');
        }
    }
}
