<?php

namespace App\System\Project\PhpHosting\WordPress;

use App\Exceptions\NotFoundException;
use App\Exceptions\ProblemException;
use App\Lib\Http\GuardedDownload;
use App\Lib\Net\EgressRefusedException;
use App\Lib\Project\ProjectFiles;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Where a plugin or theme ZIP comes from: an HTTPS URL fetched through the outbound guard, or a file already in the
 * project home, read as the file manager reads a path and removed once the install has read it.
 */
final class PackageSource
{
    public const URL = 'url';

    public const FILE = 'file';

    /** Far above the largest premium theme ZIP, far below what the core container's /tmp holds. */
    public const MAX_BYTES = 256 * 1048576;

    private function __construct(
        public readonly string $field,
        public readonly string $value,
    ) {}

    public static function url(string $url): self
    {
        return new self(self::URL, $url);
    }

    public static function file(string $path): self
    {
        return new self(self::FILE, $path);
    }

    /**
     * The `url` or `file` an install body names; null for a wordpress.org slug.
     *
     * @param  array<string, mixed>  $body
     */
    public static function of(array $body): ?self
    {
        foreach ([self::URL, self::FILE] as $field) {
            if (is_string($body[$field] ?? null) && $body[$field] !== '') {
                return new self($field, $body[$field]);
            }
        }

        return null;
    }

    /**
     * The package copied to a file in core's temp directory, which the caller deletes.
     *
     * @throws ProblemException 422 on the field when it cannot be read; a path that leaves the home is a file not found
     */
    public function copyToTemp(User $user): string
    {
        $temp = (string) tempnam(sys_get_temp_dir(), 'pa-wp-package-');
        try {
            $this->field === self::URL ? $this->download($temp) : $this->copyFromProject($user, $temp);
        } catch (\Throwable $e) {
            @unlink($temp);
            throw $e;
        }

        return $temp;
    }

    /** The caller's file is not left in the project once it was read; one that cannot go is logged, not thrown over the install's own answer. */
    public function discard(User $user): void
    {
        if ($this->field !== self::FILE) {
            return;
        }

        try {
            $user->project()->fileManager()->remove($this->value);
        } catch (\Exception $e) {
            Log::warning('Could not remove an installed WordPress package from the project', [
                'username' => $user->username,
                'file' => $this->value,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function download(string $temp): void
    {
        try {
            GuardedDownload::fetch($this->value, $temp, self::MAX_BYTES);
        } catch (EgressRefusedException $e) {
            throw ProblemException::one(self::URL, EgressRefusedException::CODE, $e->getMessage());
        } catch (\Exception $e) {
            throw ProblemException::one(self::URL, 'url_download_failed', $e->getMessage());
        }
    }

    private function copyFromProject(User $user, string $temp): void
    {
        try {
            $source = ProjectFiles::readablePathOrFail($user, $this->value);
        } catch (NotFoundException|ValidationException) {
            throw ProblemException::one(self::FILE, 'file_not_found', "File '{$this->value}' not found in project '{$user->username}'.");
        }
        $this->assertSmallEnough($source);
        if (! @copy($source, $temp)) {
            throw ProblemException::one(self::FILE, 'file_unreadable', "The file {$this->value} could not be read.");
        }
    }

    private function assertSmallEnough(string $source): void
    {
        $size = @filesize($source);
        if ($size !== false && $size > self::MAX_BYTES) {
            throw ProblemException::one(self::FILE, 'file_too_large', "The file {$this->value} is larger than the ".intdiv(self::MAX_BYTES, 1048576).' MB a package may be.');
        }
    }
}
