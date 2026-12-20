<?php

namespace App\Lib\Project;

use App\Exceptions\ProblemException;
use App\Models\User;
use App\System;
use Imagick;
use ImagickException;

/**
 * A webp thumbnail of a project image, read as the account through a download's confined stream, never as the engine.
 * The coder is forced from magic bytes, never ImageMagick's guess, and the pixel count read from the header before any pixels.
 */
final class FileThumbnail
{
    /** Largest source file accepted, in bytes. */
    public const MAX_SOURCE_BYTES = 50 * 1024 * 1024;

    /** Largest source image accepted, in pixels. */
    public const MAX_SOURCE_PIXELS = 50 * 1000 * 1000;

    /** Quality the grid's thumbnails are encoded at. */
    public const WEBP_QUALITY = 80;

    private const UNSUPPORTED_MESSAGE = 'The file is not an image this endpoint can thumbnail (png, jpeg, gif or webp).';

    private const TOO_LARGE_MESSAGE = 'The image is too large to thumbnail (over 50 MB or 50 megapixels).';

    private const MEMORY_BYTES = 256 * 1024 * 1024;

    private const MAP_BYTES = 512 * 1024 * 1024;

    private const TIME_SECONDS = 30;

    private const DISK_BYTES = 512 * 1024 * 1024;

    /** A read named with a scene spec decodes only that frame of an animated GIF or WebP. */
    private const FIRST_FRAME_ONLY = 'source[0]';

    /** Enough of the file to tell its format by sniffFormat(). */
    private const MAGIC_BYTES = 12;

    public function __construct(private readonly ?System $system = null) {}

    /**
     * The ETag of this thumbnail, or null when the account has no such readable file. It is taken from the opened
     * file itself, so a link follows its target, and a file that is no image is refused here, not answered 304.
     */
    public function etag(User $user, string $path, int $width, int $height, string $fit): ?string
    {
        $handle = $this->open($user, $path);
        if ($handle === null) {
            return null;
        }
        try {
            $stat = self::regularFileStat($handle);
            if ($stat === null) {
                return null;
            }
            $head = fread($handle, self::MAGIC_BYTES);
        } finally {
            fclose($handle);
        }
        if ($head === false || self::sniffFormat($head) === null) {
            throw self::unsupported();
        }

        return sha1(implode("\n", [
            $path,
            $stat['dev'],
            $stat['ino'],
            $stat['mtime'],
            $stat['ctime'],
            $stat['size'],
            $width,
            $height,
            $fit,
        ]));
    }

    /** The webp bytes, or null when the account has no such readable file. */
    public function render(User $user, string $path, int $width, int $height, string $fit): ?string
    {
        $handle = $this->open($user, $path);
        if ($handle === null) {
            return null;
        }
        try {
            $bytes = self::regularFileStat($handle) === null ? null : $this->readSource($handle);
        } finally {
            fclose($handle);
        }
        if ($bytes === null) {
            return null;
        }

        $format = self::sniffFormat($bytes);
        if ($format === null) {
            throw self::unsupported();
        }

        $this->assertDecodable($bytes, $format);
        $image = $this->decode($bytes, $format);
        try {
            return $this->thumbnail($image, $width, $height, $fit);
        } finally {
            $image->clear();
        }
    }

    /**
     * The file opened as the account, or null when there is no such file the account can read.
     *
     * @return resource|null
     */
    private function open(User $user, string $path)
    {
        $stream = ProjectFiles::readablePath($user, $path, $this->system);
        if ($stream === null) {
            return null;
        }
        $handle = @fopen($stream, 'rb');

        return $handle === false ? null : $handle;
    }

    /**
     * What identifies this version of the opened file, refused when too large, or null when it is no regular file.
     *
     * @param  resource  $handle
     * @return array{dev: int, ino: int, mtime: int, ctime: int, size: int}|null
     */
    private static function regularFileStat($handle): ?array
    {
        $stat = fstat($handle);
        if ($stat === false || ($stat['mode'] & 0o170000) !== 0o100000) {
            return null;
        }
        self::assertSourceSize((int) $stat['size']);

        return [
            'dev' => $stat['dev'],
            'ino' => $stat['ino'],
            'mtime' => $stat['mtime'],
            'ctime' => $stat['ctime'],
            'size' => $stat['size'],
        ];
    }

    /**
     * The source bytes, capped: a file that grew since the stat is refused
     * rather than read whole.
     *
     * @param  resource  $handle
     */
    private function readSource($handle): ?string
    {
        $bytes = @stream_get_contents($handle, self::MAX_SOURCE_BYTES + 1);
        if ($bytes === false) {
            return null;
        }
        self::assertSourceSize(strlen($bytes));

        return $bytes;
    }

    private function assertDecodable(string $bytes, string $format): void
    {
        self::configureLimits();
        $probe = self::firstFrameReader($format);
        try {
            $probe->pingImageBlob($bytes);
            self::assertPixels($probe->getImageWidth(), $probe->getImageHeight());
        } catch (ImagickException) {
            throw self::unsupported();
        } finally {
            $probe->clear();
        }
    }

    private function decode(string $bytes, string $format): Imagick
    {
        $image = self::firstFrameReader($format);
        try {
            $image->readImageBlob($bytes);
            $image->setIteratorIndex(0);

            return $image->getImage();
        } catch (ImagickException) {
            throw self::unsupported();
        } finally {
            $image->clear();
        }
    }

    /**
     * The clone keeps the wand format pinned for reading, so setImageFormat
     * alone would encode the source bytes (a png or jpeg "webp").
     */
    private function thumbnail(Imagick $image, int $width, int $height, string $fit): string
    {
        $image->autoOrient();
        if ($fit === 'cover') {
            $image->cropThumbnailImage($width, $height);
        } else {
            $image->thumbnailImage($width, $height, true);
        }
        $image->setFormat('webp');
        $image->setImageFormat('webp');
        $image->setImageCompressionQuality(self::WEBP_QUALITY);
        $image->stripImage();

        return $image->getImageBlob();
    }

    /**
     * The coder for a supported image, from its own magic bytes, or null. Forcing it keeps ImageMagick's own format
     * detection, and the coders it can reach, SVG included, out of the path.
     */
    private static function sniffFormat(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return 'png';
        }
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'jpeg';
        }
        if (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a')) {
            return 'gif';
        }
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'webp';
        }

        return null;
    }

    private static function firstFrameReader(string $format): Imagick
    {
        $reader = new Imagick;
        $reader->setFormat($format);
        $reader->setFilename(self::FIRST_FRAME_ONLY);

        return $reader;
    }

    private static function assertPixels(int $width, int $height): void
    {
        if ($width * $height > self::MAX_SOURCE_PIXELS) {
            throw ProblemException::one('path', 'image_too_large', self::TOO_LARGE_MESSAGE);
        }
    }

    private static function assertSourceSize(int $bytes): void
    {
        if ($bytes > self::MAX_SOURCE_BYTES) {
            throw ProblemException::one('path', 'image_too_large', self::TOO_LARGE_MESSAGE);
        }
    }

    private static function unsupported(): ProblemException
    {
        return ProblemException::one('path', 'unsupported_image', self::UNSUPPORTED_MESSAGE);
    }

    private static function configureLimits(): void
    {
        Imagick::setResourceLimit(Imagick::RESOURCETYPE_MEMORY, self::MEMORY_BYTES);
        Imagick::setResourceLimit(Imagick::RESOURCETYPE_MAP, self::MAP_BYTES);
        Imagick::setResourceLimit(Imagick::RESOURCETYPE_AREA, self::MAX_SOURCE_PIXELS);
        Imagick::setResourceLimit(Imagick::RESOURCETYPE_TIME, self::TIME_SECONDS);
        Imagick::setResourceLimit(Imagick::RESOURCETYPE_DISK, self::DISK_BYTES);
    }
}
