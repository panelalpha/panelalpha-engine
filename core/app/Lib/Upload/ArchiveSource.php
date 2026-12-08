<?php

namespace App\Lib\Upload;

use App\Lib\Project\Create\CreateShape;
use App\Lib\Project\Image\ImageSource;

/**
 * Where an archive deploy reads its archive from: a file in the project home, an upload, a URL, or an image source's
 * compose file. Anything but the file is put into the project for that one deploy and removed after it.
 */
final class ArchiveSource
{
    public const PATH = 'path';

    public const UPLOAD = 'upload';

    public const URL = 'url';

    public const IMAGE = 'image';

    private function __construct(public readonly string $kind, public readonly string $value) {}

    public static function path(string $zipPath): self
    {
        return new self(self::PATH, $zipPath);
    }

    public static function upload(string $uploadId): self
    {
        return new self(self::UPLOAD, $uploadId);
    }

    public static function url(string $url): self
    {
        return new self(self::URL, $url);
    }

    public static function image(ImageSource $source): self
    {
        return new self(self::IMAGE, (string) json_encode($source->toArray(), JSON_UNESCAPED_SLASHES));
    }

    public function imageSource(): ?ImageSource
    {
        $data = $this->kind === self::IMAGE ? json_decode($this->value, true) : null;

        return is_array($data) ? ImageSource::fromArray($data) : null;
    }

    /** @param ?array<string, mixed> $data */
    public static function fromArray(?array $data): ?self
    {
        $kind = $data['kind'] ?? null;
        $value = $data['value'] ?? null;
        if (! in_array($kind, [self::PATH, self::UPLOAD, self::URL, self::IMAGE], true) || ! is_string($value)) {
            return null;
        }

        return new self($kind, $value);
    }

    /** @return array{kind: string, value: string} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'value' => $this->value];
    }

    /** Put into the project for this deploy alone, so removed after it. */
    public function isDropped(): bool
    {
        return $this->kind !== self::PATH;
    }

    /**
     * What the project records as its source, for GET /projects/{name}: the one key it came by.
     *
     * @return array<string, mixed>
     */
    public function recorded(): array
    {
        $image = $this->imageSource();
        if ($image !== null) {
            return $image->recorded();
        }

        return ['type' => CreateShape::SOURCE_ARCHIVE] + match ($this->kind) {
            self::UPLOAD => ['upload_id' => $this->value],
            self::URL => ['url' => self::shownUrl($this->value)],
            default => ['path' => $this->value],
        };
    }

    /**
     * What the deploy task shows of it, beside its `zip_path`.
     *
     * @return array<string, string>
     */
    public function taskDetails(): array
    {
        return match ($this->kind) {
            self::UPLOAD => ['upload_id' => $this->value],
            self::URL => ['archive_url' => self::shownUrl($this->value)],
            self::IMAGE => ['image' => (string) $this->imageSource()?->image],
            default => [],
        };
    }

    /** An archive URL as it is recorded and shown: no credentials, query or fragment, where a presigned URL carries its signature. */
    public static function shownUrl(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host'])) {
            return (string) preg_replace('/[?#].*\z/s', '', $url);
        }
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return ($parts['scheme'] ?? 'https').'://'.$parts['host'].$port.($parts['path'] ?? '');
    }

    /** $text with every URL in it as {@see shownUrl()} shows it: a failed download names the URL, or where it redirected. */
    public static function withShownUrls(string $text): string
    {
        return (string) preg_replace_callback(
            '#\b[a-z][a-z0-9+.-]*://[^\s\'"`<>]+#i',
            static fn (array $url): string => self::shownUrl($url[0]),
            $text,
        );
    }
}
