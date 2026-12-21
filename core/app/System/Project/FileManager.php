<?php

namespace App\System\Project;

use App\Exceptions\NotFoundException;
use App\Exceptions\ProblemException;
use App\Lib\Deploy\Source\ArchiveSafety;
use App\Lib\Deploy\Source\ArchiveUnpackedSize;
use App\Lib\Deploy\Source\UploadedArchive;
use App\Lib\Http\OutboundUrl;
use App\System\Filesystem as EngineFilesystem;
use App\System\Privileged;
use App\System\Privileged\AccountFileManager;
use App\System\Privileged\Exchange;
use App\System\Project as UserProject;
use App\System\Services\Webserver\VhostLock;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

class FileManager
{
    /**
     * Root-owned, beside the account homes: on their filesystem, so an unpacked entry is renamed into
     * place, and outside every home, so no account's container can reach what is being unpacked.
     */
    private const UNZIP_STAGE_NAME = '.panelalpha-unzip-stage';

    /** 255, the longest file name, less the suffix the write stages the file under ({@see assertNameFits()}). */
    public const int MAX_UPLOAD_NAME_BYTES = 233;

    /** Past this age a stage directory is a killed request's, not a live one's. */
    private const UNZIP_STALE_MINUTES = 1440;

    /** Largest download accepted from a URL, in bytes. */
    public const MAX_FETCH_BYTES = OutboundUrl::MAX_DOWNLOAD_BYTES;

    /** zip's exit code when there is nothing to archive; it writes no archive then. */
    private const ZIP_NOTHING_TO_DO = 12;

    /** zip's exit code when some names were missing or unreadable; the archive it wrote lacks them. */
    private const ZIP_UNREADABLE = 18;

    /** What ignore_empty lets through. */
    private const ZIP_EMPTY_EXIT_CODES = [self::ZIP_NOTHING_TO_DO, self::ZIP_UNREADABLE];

    /** curl's exit code for --max-filesize, hit before the transfer or part way through it. */
    private const CURL_FILE_TOO_LARGE = 63;

    /** The confinement and move scripts' exit code for a path that resolves outside the home. */
    private const CONFINE_OUTSIDE_EXIT_CODE = 3;

    /** The write, mkdir and remove scripts' exit code for a folder the account cannot write to. */
    private const WRITE_UNWRITABLE_EXIT_CODE = 6;

    /** The write script's exit code for a target that is a folder; nothing was written. */
    private const WRITE_ONTO_FOLDER_EXIT_CODE = 7;

    /** The code of a write the account's disk or inode quota stopped; the write script then leaves no file behind. */
    public const QUOTA_EXCEEDED = 'disk_quota_exceeded';

    /** Lines of a command's refusal kept in the answer. */
    private const REFUSAL_LINES = 5;

    /** Characters kept of each line of a command's refusal. */
    private const REFUSAL_LINE_CHARS = 400;

    /** The move script's exit code for entries the destination already holds. */
    private const MOVE_TAKEN_EXIT_CODE = 4;

    /**
     * The move script's exit code for a rename that failed after the destination was checked and found writable:
     * an entry appeared there in between, and may already be gone again, so it is not looked at a second time.
     */
    private const MOVE_RACED_EXIT_CODE = 5;

    /** The move script's exit code for a destination, or the folder it would be made in, the account cannot write to; it prints that folder. */
    private const MOVE_READ_ONLY_EXIT_CODE = 6;

    /** What unzip unpacks, by the archive's name, case aside: `.tar.gz` ahead of `.gz`, which it ends in too. */
    private const UNZIP_FORMATS = ['.zip' => 'zip', '.tar.gz' => 'tar', '.tgz' => 'tar', '.gz' => 'gz'];

    /** Names a refusal shows of the entries the destination already holds. */
    private const TAKEN_NAMES_SHOWN = 10;

    /** Entries one listing returns when the caller does not cap it. */
    public const LIST_DEFAULT_LIMIT = 5000;

    /** Most entries one listing may return. */
    public const LIST_MAX_LIMIT = 20000;

    public function __construct(
        private readonly UserProject $project,
        private readonly ?string $unzipStageRoot = null,
        private readonly int $unzipMaxBytes = ArchiveSafety::MAX_UNCOMPRESSED_BYTES,
        private readonly int $fetchMaxBytes = self::MAX_FETCH_BYTES,
    ) {}

    public function homeDirPath(): string
    {
        return $this->project->homeDirPath();
    }

    public function storage(): Filesystem
    {
        return Storage::build([
            'driver' => 'local',
            'root' => $this->homeDirPath(),
            'throw' => true,
        ]);
    }

    /**
     * Resolve a caller-supplied path into an absolute path under this Project's home.
     *
     * @throws ValidationException
     */
    public function resolvePath(string $path): string
    {
        if (self::isAtOrBelow($path, '/var/www')) {
            $legacyHome = $this->project->model()->getHomeDir() ?? $this->homeDirPath();
            $path = Str::replaceFirst('/var/www', $legacyHome, $path);
        }
        $absolute = Str::startsWith($path, '/');
        $dir = Str::endsWith($path, '/');
        $clean = self::sanitizePath($path);
        if ($clean === false) {
            throw ValidationException::withMessages([
                'path' => 'Invalid path',
            ]);
        }
        $home = $this->homeDirPath();
        if ($absolute && self::isAtOrBelow('/'.$clean, $home)) {
            $clean = Str::after('/'.$clean, $home);
        }

        return $home.'/'.ltrim($clean, '/').($dir ? '/' : '');
    }

    /** By whole segments: `/home/alice2` is not below `/home/alice`. */
    private static function isAtOrBelow(string $path, string $dir): bool
    {
        return $path === $dir || Str::startsWith($path, rtrim($dir, '/').'/');
    }

    /**
     * Written as the account, like every other operation here, so a symlink the account planted
     * (`~/x -> /etc/cron.d/x`, or into another account's home) cannot redirect a root write.
     */
    public function putContents(string $path, string $contents): void
    {
        $path = $this->resolvePath($path);
        // `dir/file.txt/` names a folder, and the copy would drop the slash and write the file.
        if (str_ends_with($path, '/')) {
            throw ProblemException::one('path', 'is_a_directory', rtrim($this->homeRelativePath($path), '/').'/ names a folder, so no file was written: send the file\'s path without the trailing slash.');
        }
        $staged = Exchange::fileHolding('pa-put-', $contents);
        try {
            $this->writeAsUser($staged, $path);
        } finally {
            @unlink($staged);
        }
    }

    /**
     * Copy an engine-side file to $path as the account, with $mode. It is written beside $path as a partial file and
     * renamed once complete, so a copy cut short leaves nothing at $path, and no other mode is ever seen there.
     */
    public function putFile(string $source, string $path, string $mode): void
    {
        $path = $this->resolvePath($path);
        $this->assertInsideHome([$path]);
        $partial = dirname($path).'/.pa-put-'.bin2hex(random_bytes(6)).'.part';
        try {
            $this->writeAsUser($source, $partial);
            $this->chmod($partial, $mode);
            $this->assertSucceeded($this->runAsAccount($this->commands()->renameOver($partial, $path, $this->homeDirPath())));
        } finally {
            $this->runAsAccount($this->commands()->removeFile($partial));
        }
    }

    public function mkdir(string $path, bool $parents = false): void
    {
        $path = $this->resolvePath($path);
        $this->assertInsideHome([$path]);
        $process = $this->runAsAccount($this->commands()->makeFolder($path, $parents, $this->homeDirPath()));
        $missing = $process->getExitCode() !== 0 && ! $parents ? $this->firstMissingFolder($path) : null;
        if ($missing !== null) {
            throw $this->missingFolder($path, 'created', $missing, 'Create it first, or send parents: true to create the missing folders too.');
        }
        if ($process->getExitCode() === self::WRITE_UNWRITABLE_EXIT_CODE) {
            throw $this->unwritableFolderFor($path, 'created', $process->getOutput());
        }
        // mkdir's own text names the absolute path in the home; an entry that is already there is the caller's
        // mistake, so it is answered as one, by its path inside the project.
        if ($process->getExitCode() !== 0 && ! $parents && $this->exists($path)) {
            throw ProblemException::one('path', 'already_exists', $this->homeRelativePath($path).' already exists.');
        }
        $this->assertSucceeded($process);
    }

    public function moveUploadedFile(string $path, UploadedFile $file): void
    {
        $this->assertNameUnchanged($file);
        $this->assertNameIsUtf8($file);
        $this->assertNameFits($file);
        $path = $this->resolvePath($path);
        $targetDir = rtrim($path, '/');
        $target = $targetDir.'/'.$file->getClientOriginalName();

        $this->writeAsUser($file->path(), $target, 'file');
    }

    /**
     * PHP's multipart parser keeps only the part after the last `/` or `\`, so a name with a folder part
     * would write over a file the request never named.
     */
    private function assertNameUnchanged(UploadedFile $file): void
    {
        $sent = $file->getClientOriginalPath();
        $read = $file->getClientOriginalName();
        if ($sent === $read) {
            return;
        }

        throw ProblemException::one(
            'file',
            'file_name_changed',
            "The file name '{$sent}' would be stored as '{$read}': send a plain file name with no folder part.",
        );
    }

    /**
     * A file name holds at most 255 bytes, and the write stages the file beside its target under the name and a
     * 22-byte suffix (`.panelalpha-XXXXXXXXXX`). A longer name failed in the shell, whose error named the engine's
     * staged copy and the command, as a 400.
     */
    private function assertNameFits(UploadedFile $file): void
    {
        $bytes = strlen($file->getClientOriginalName());
        if ($bytes <= self::MAX_UPLOAD_NAME_BYTES) {
            return;
        }

        throw ProblemException::one(
            'file',
            'file_name_too_long',
            "The file name is {$bytes} bytes long; an uploaded file's name may be at most ".self::MAX_UPLOAD_NAME_BYTES.' bytes. Rename the file, then upload it.',
            ['max_bytes' => self::MAX_UPLOAD_NAME_BYTES],
        );
    }

    /**
     * A name that is not UTF-8 lists with U+FFFD in its place (JSON has no other way to carry it), and that is not
     * the name on disk: nobody could open, rename or delete the file through the API afterwards.
     */
    private function assertNameIsUtf8(UploadedFile $file): void
    {
        if (mb_check_encoding($file->getClientOriginalName(), 'UTF-8')) {
            return;
        }

        throw ProblemException::one(
            'file',
            'file_name_not_utf8',
            'The file name is not valid UTF-8: rename the file to a UTF-8 name, then upload it.',
        );
    }

    /**
     * Copy an engine-side file to $target as the account, creating its parent directories. The source
     * is made readable for that: it is in the exchange directory, which no account can list.
     */
    private function writeAsUser(string $source, string $target, string $field = 'path'): void
    {
        if (! Exchange::holds($source)) {
            $this->writeStagedAsUser($source, $target, $field);

            return;
        }
        $this->assertInsideHome([$target]);
        @chmod($source, 0644);
        $process = $this->runAsAccount($this->commands()->writeCopy($source, $target, $this->homeDirPath()));
        if ($process->getExitCode() === self::WRITE_UNWRITABLE_EXIT_CODE) {
            $missing = $this->firstMissingFolder($target);
            throw $missing === null
                ? $this->unwritableFolder(dirname($target))
                : $this->missingFolder($target, 'written', $missing, $this->homeRelativePath(dirname($missing))
                    ." is not a folder the project's account can create it in.");
        }
        if ($process->getExitCode() === self::WRITE_ONTO_FOLDER_EXIT_CODE) {
            throw ProblemException::one($field, 'is_a_directory', $this->homeRelativePath($target).' is a folder, so no file was written there: choose another name.');
        }
        if (! $process->isSuccessful() && self::ranIntoTheQuota($process)) {
            throw ProblemException::one('path', self::QUOTA_EXCEEDED, "The project has reached its disk space or file limit, so the file was not written: free some space or raise the project's limits.");
        }
        if (self::refusedOutsideHome($process)) {
            throw $this->outsideHome($field, $process);
        }
        try {
            $this->assertSucceeded($process);
        } catch (\Exception $e) {
            // cat names the staged copy when the write fails (a full quota does): an engine path the caller never sent.
            throw new \Exception(str_replace([$source, $target], $this->homeRelativePath($target), $e->getMessage()));
        }
    }

    /** The account's quota covers its blocks and its inodes alike; either one full fails the write with EDQUOT. */
    private static function ranIntoTheQuota(Process $process): bool
    {
        return stripos($process->getErrorOutput().$process->getOutput(), 'Disk quota exceeded') !== false;
    }

    /** Only the exchange directory is the root broker's too. */
    private function writeStagedAsUser(string $source, string $target, string $field): void
    {
        $staged = Exchange::file('pa-put-');
        try {
            if (! @copy($source, $staged)) {
                throw new \RuntimeException('Cannot stage the file contents');
            }
            $this->writeAsUser($staged, $target, $field);
        } finally {
            @unlink($staged);
        }
    }

    /**
     * The refusal of a change to $path refused in $dir, a folder the account cannot write to. It names both: $dir is
     * where the change was refused (the folder an entry sits in, or the nearest one that exists), so naming it alone
     * answered a remove of `/example.com` with `/ is not a folder ...`, a path the caller never sent.
     */
    private function unwritableFolderFor(string $path, string $change, string $dir): ProblemException
    {
        return ProblemException::one(
            'path',
            'not_writable',
            $this->homeRelativePath($path)." cannot be {$change}: ".$this->homeRelativePath($dir)
                ." is not a folder the project's account can write to.",
            ['folder' => $this->homeRelativePath($dir)],
        );
    }

    /**
     * The topmost folder above $path that is not there, or null when the folder $path goes into exists. Without it the
     * refusal named the nearest folder that exists, often the home itself, which is not what is wrong.
     */
    private function firstMissingFolder(string $path): ?string
    {
        $home = rtrim($this->homeDirPath(), '/');
        $missing = null;
        for ($dir = dirname(rtrim($path, '/')); $dir !== $home && self::isAtOrBelow($dir, $home); $dir = dirname($dir)) {
            if ($this->exists($dir)) {
                break;
            }
            $missing = $dir;
        }

        return $missing;
    }

    private function missingFolder(string $path, string $change, string $missing, string $hint): ProblemException
    {
        return ProblemException::one(
            'path',
            'folder_missing',
            $this->homeRelativePath($path)." cannot be {$change}: ".$this->homeRelativePath($missing)." does not exist. {$hint}",
            ['folder' => $this->homeRelativePath($missing)],
        );
    }

    private function unwritableFolder(string $dir, string $field = 'path'): ProblemException
    {
        return ProblemException::one(
            $field,
            'not_writable',
            $this->homeRelativePath($dir)." is not a folder the project's account can write to: choose a folder inside the project.",
        );
    }

    /** Every link followed, the last one too: test -e answers for the target. */
    public function exists(string $path): bool
    {
        $path = $this->resolvePath($path);
        $this->assertInsideHome([$path]);
        $process = $this->runAsAccount($this->commands()->exists($path));

        return $process->getExitCode() === 0;
    }

    /**
     * A regular file inside the home, links followed, as the account sees it. Outside the home is
     * "no file", not a refusal: either answer about what is there would be an oracle.
     */
    public function isFile(string $path): bool
    {
        try {
            return $this->isInsideHomeFile($path);
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * {@see isFile()}, refusing a path outside the home instead of answering "no file": a caller about to read
     * the file says why it cannot rather than claiming there is none.
     */
    public function isInsideHomeFile(string $path): bool
    {
        $path = $this->resolvePath($path);
        try {
            $this->assertInsideHome([$path]);
        } catch (ProblemException $e) {
            throw $e;
        } catch (\Exception) {
            return false;
        }

        return $this->runAsAccount($this->commands()->isFile($path))->getExitCode() === 0;
    }

    /**
     * Where the regular file at the absolute $path lands, every link followed, as the account sees
     * it; null when there is none. Not confined: the caller judges where it lands, as UploadedArchive does.
     */
    public function resolvedFile(string $path): ?string
    {
        $process = $this->runAsAccount($this->commands()->resolvedFile($path));
        $target = rtrim($process->getOutput(), "\n");

        return $process->getExitCode() === 0 && $target !== '' ? $target : null;
    }

    /**
     * The entry at $path. Like exists(): a link out of the home is refused, not described.
     *
     * @return array<string, mixed>
     */
    public function stat(string $path): array
    {
        $path = $this->resolvePath($path);
        $this->assertInsideHome([$path]);
        if (in_array($this->entryType($path), ['missing', 'dangling'], true)) {
            throw new NotFoundException("No such file or directory: {$path}");
        }

        $directory = rtrim($path, '/');
        $process = $this->runAsAccount($this->commands()->entryFields($directory));
        $this->assertSucceeded($process);
        $fields = $this->entryFields($process->getOutput());

        return $this->entryFromFields($directory, $fields[0]);
    }

    /**
     * The entries of one directory, read as the account. Directories first, then names in byte order.
     *
     * @return array{entries: list<array<string, mixed>>, path: string, truncated: bool, total: int}
     */
    public function list(string $path, bool $showHidden = true, int $limit = self::LIST_DEFAULT_LIMIT): array
    {
        $path = $this->resolvePath($path);
        $this->assertFieldInsideHome('path', $path);
        $this->assertListable($path);

        [$total, $entries] = $this->readPage($path, $showHidden, $limit);
        $this->flagSubdirectories($path, $entries);

        return [
            'entries' => array_values($entries),
            'path' => $this->homeRelativePath($path),
            'truncated' => $total > $limit,
            'total' => $total,
        ];
    }

    /** A listing is about a directory: a file is a refusal to act on, a missing path is not found. */
    private function assertListable(string $path): void
    {
        $type = $this->entryType($path);
        if (in_array($type, ['missing', 'dangling'], true)) {
            throw new NotFoundException("No such file or directory: {$path}");
        }
        if (! in_array($type, ['dir', 'dir-link'], true)) {
            throw ProblemException::one('path', 'not_a_directory', 'The path is not a directory.');
        }
    }

    /**
     * The first $limit entries, directories first and then names in byte order, and how many there are.
     * A directory may hold millions, so the account sorts them and PHP never holds more than the page.
     *
     * @return array{0: int, 1: list<array<string, mixed>>}
     */
    private function readPage(string $path, bool $showHidden, int $limit): array
    {
        $directory = rtrim($path, '/');
        $process = $this->runAsAccount($this->commands()->listPage($directory.'/', $limit, $showHidden));
        $output = $process->getOutput();
        if ($process->getExitCode() !== 0 && $output === '') {
            // The listing fails the same way for a folder the account may not read as for one that is gone.
            if (in_array($this->typeOrNull($directory), ['dir', 'dir-link'], true)) {
                throw $this->closedFolder($directory);
            }

            throw new NotFoundException("No such file or directory: {$path}");
        }
        if ($output === '') {
            return [0, []];
        }

        [$total, $rows] = explode("\0", $output, 2);
        $entries = array_map(
            fn (array $fields): array => $this->entryFromFields($directory.'/'.$fields[0], $fields),
            $this->entryFields($rows),
        );

        return [(int) $total, $entries];
    }

    /**
     * @return list<list<string>>
     */
    private function entryFields(string $output): array
    {
        $fields = explode("\0", $output);
        array_pop($fields);

        return array_chunk($fields, substr_count(AccountFileManager::ENTRY_FIELDS, '\0'));
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private function entryFromFields(string $absolutePath, array $fields): array
    {
        [$name, $type, $size, $mtime, $mode, $uid, $gid, $target, $targetType] = $fields;
        $isLink = $type === 'l';
        $showsTarget = $isLink && $this->linkStaysInHome($absolutePath, $target);

        return [
            'name' => $name,
            'path' => $this->homeRelativePath($absolutePath),
            'type' => $this->entryTypeFromFind($type),
            'size' => (int) $size,
            'mtime' => (int) $mtime,
            'mode' => str_pad($mode, 4, '0', STR_PAD_LEFT),
            'uid' => (int) $uid,
            'gid' => (int) $gid,
            'target' => $showsTarget ? $target : null,
            'target_type' => $showsTarget ? $this->linkTargetType($targetType) : null,
            'has_subdirectories' => null,
        ];
    }

    /** By name alone: where a link outside the home points, and what is there, is not the project's to read. */
    private function linkStaysInHome(string $linkPath, string $target): bool
    {
        $home = EngineFilesystem::lexicalPath($this->homeDirPath());
        $resolved = EngineFilesystem::lexicalPath(str_starts_with($target, '/') ? $target : dirname($linkPath).'/'.$target);

        return $resolved === $home || str_starts_with($resolved, $home.'/');
    }

    /** A pipe, socket or device is no file: every read route refuses it. */
    private function entryTypeFromFind(string $type): string
    {
        return match ($type) {
            'd' => 'dir',
            'l' => 'link',
            'f' => 'file',
            default => 'other',
        };
    }

    private function linkTargetType(string $type): string
    {
        return match ($type) {
            'd' => 'dir',
            'f' => 'file',
            default => 'missing',
        };
    }

    /** A path as every other file route accepts it: relative to the home, with a leading slash. */
    public function homeRelativePath(string $path): string
    {
        $home = rtrim($this->homeDirPath(), '/');
        $relative = rtrim(Str::after(rtrim($path, '/'), $home), '/');

        return $relative === '' ? '/' : $relative;
    }

    /**
     * Below a folder the account may not enter, every entry reads as missing. The nearest folder above $path that is
     * there is checked: one the account cannot enter is refused as a permission, so "not found" means nothing is there.
     *
     * @throws ProblemException 403 `permission_denied` on path
     */
    public function assertNotBehindAClosedFolder(string $path): void
    {
        $home = rtrim($this->homeDirPath(), '/');
        $dir = dirname(rtrim($this->resolvePath($path), '/'));
        while (self::isAtOrBelow($dir, $home)) {
            if (in_array($this->typeOrNull($dir), ['dir', 'dir-link'], true)) {
                // `test -e dir/.` needs the search permission the account lacks for a closed folder.
                if ($this->typeOrNull($dir.'/.') === 'missing') {
                    throw $this->closedFolder($dir);
                }

                return;
            }
            $dir = dirname($dir);
        }
    }

    private function closedFolder(string $dir): ProblemException
    {
        $e = ProblemException::one(
            'path',
            'permission_denied',
            $this->homeRelativePath($dir)." is a folder the project's account is not allowed to open: change its permissions to read what is in it.",
        );
        $e->status = 403;

        return $e;
    }

    /** What entryType() answers, or null when the account's answer cannot be read. */
    private function typeOrNull(string $path): ?string
    {
        try {
            return $this->entryType($path);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     */
    private function flagSubdirectories(string $path, array &$entries): void
    {
        $parents = null;
        foreach ($entries as &$entry) {
            if ($entry['type'] !== 'dir') {
                continue;
            }
            $parents ??= $this->subdirectoryParents($path);
            $entry['has_subdirectories'] = isset($parents[$entry['name']]);
        }
    }

    /**
     * Names of the immediate subdirectories that themselves hold a directory, in one find.
     *
     * @return array<string, true>
     */
    private function subdirectoryParents(string $path): array
    {
        $process = $this->runAsAccount($this->commands()->subdirectoryParents(rtrim($path, '/').'/'));
        $parents = [];
        foreach (explode("\0", $process->getOutput()) as $parent) {
            if ($parent !== '') {
                $parents[basename($parent)] = true;
            }
        }

        return $parents;
    }

    /** The source without its trailing slash, so the entry confined is the one moved: `d/` follows a link swapped in for `d`. */
    public function mv(string $sourcePath, string $destPath): void
    {
        $sourcePath = rtrim($this->resolvePath($sourcePath), '/');
        $destPath = $this->resolvePath($destPath);
        $this->refuseMoveIntoItself($sourcePath, $destPath);
        $this->assertInsideHome([$destPath], [$sourcePath]);
        $this->refuseMissingMoveSource($sourcePath);
        $this->assertSucceeded($this->runAsAccount($this->commands()->moveEntry($sourcePath, $destPath, $this->homeDirPath())));
    }

    /** mv's own refusal quotes the shell line; a dangling link is still an entry mv moves. */
    private function refuseMissingMoveSource(string $sourcePath): void
    {
        if ($this->entryType($sourcePath) === 'missing') {
            throw ProblemException::one('source_path', 'not_found', 'No file or folder at '.$this->homeRelativePath($sourcePath).'.');
        }
    }

    /** The source without its trailing slash, so the entry confined is the one copied: `d/` follows a link swapped in for `d`. */
    public function cp(string $sourcePath, string $destPath): void
    {
        $sourcePath = rtrim($this->resolvePath($sourcePath), '/');
        $destPath = $this->resolvePath($destPath);
        $this->refuseCopyIntoItself($sourcePath, $destPath);
        $this->assertInsideHome([$destPath], [$sourcePath]);
        $this->assertSucceeded($this->runAsAccount($this->commands()->copyEntry($sourcePath, $destPath, $this->homeDirPath())));
    }

    /** mv refuses a move onto itself or into a folder below itself only after it ran, with its shell line. */
    private function refuseMoveIntoItself(string $sourcePath, string $destPath): void
    {
        $source = rtrim($sourcePath, '/');
        if (! self::isAtOrBelow(rtrim($destPath, '/'), $source)) {
            return;
        }

        throw ProblemException::one(
            'dest_path',
            'destination_inside_source',
            'Cannot move '.$this->homeRelativePath($source).' into itself: choose a destination outside it.',
        );
    }

    /**
     * `cp -a dir dir` (or into a folder below it) copies one level before it notices and fails, so every retry
     * nests the folder once more. Refused before anything is copied.
     */
    private function refuseCopyIntoItself(string $sourcePath, string $destPath): void
    {
        $source = rtrim($sourcePath, '/');
        if (! self::isAtOrBelow(rtrim($destPath, '/'), $source)) {
            return;
        }

        throw ProblemException::one(
            'dest_path',
            'destination_inside_source',
            'Cannot copy '.$this->homeRelativePath($source).' into itself: choose a destination outside it.',
        );
    }

    /**
     * Archive $path into $zipPath, replacing what is there. zip itself adds to an archive that exists, so it writes a
     * new one beside $zipPath (which also keeps zip from adding `.zip` to a name without it), renamed over $zipPath
     * once complete: a file deleted since the last archive is not in the new one, and a failed zip leaves nothing.
     *
     * @return list<string> the entries zip left out, such as a FIFO, which an archive cannot hold
     */
    public function zip(
        string $zipPath,
        string $path,
        bool $skipParents = false,
        ?int $compressionLevel = null,
        ?string $fromDate = null,
        bool $ignoreEmpty = false,
    ): array {
        $zipPath = rtrim($this->resolvePath($zipPath), '/');
        $path = $this->resolvePath($path);
        $this->assertInsideHome([$zipPath, $path]);
        $this->refuseZipIntoItself($zipPath, $path);
        if ($zipPath === rtrim($this->homeDirPath(), '/')) {
            throw $this->zipPathIsAFolder($zipPath);
        }

        $partial = dirname($zipPath).'/.pa-zip-'.bin2hex(random_bytes(6)).'.zip';
        $workdir = null;
        $command = $this->commands()->zip($partial, $path, $compressionLevel, $fromDate);
        if ($skipParents) {
            $workdir = dirname($path);
            if (! $this->isDirectory($workdir)) {
                throw $this->nothingToZip($path);
            }
            $command = $this->commands()->zipFrom($workdir, $partial, basename($path), $compressionLevel, $fromDate, $this->homeDirPath());
        }
        // zip names a missing entry only as "nothing to do", which ignore_empty would take for an empty selection.
        if (in_array($this->entryType($path), ['missing', 'dangling'], true)) {
            throw $this->nothingToZip($path);
        }

        try {
            $process = $this->runAsAccount($command);
            // Refused before zip ran, the folder printed: zip itself only says "Permission denied" about a temp file.
            if ($process->getExitCode() === self::WRITE_UNWRITABLE_EXIT_CODE && str_starts_with($process->getOutput(), '/')) {
                throw $this->unwritableFolder($process->getOutput(), 'zip_path');
            }
            $this->assertZipped($process, $path, $fromDate, $ignoreEmpty, $workdir, $partial, $zipPath);
            // Nothing to do writes no archive: whatever was at zip_path stays.
            if ($process->getExitCode() !== self::ZIP_NOTHING_TO_DO) {
                $this->placeArchive($partial, $zipPath);
            }
        } finally {
            $this->runAsAccount($this->commands()->removeFile($partial));
        }

        return [
            ...array_map(
                fn (string $name): string => $this->zipMemberPath($name, $workdir).' was left out: a zip archive holds files, folders and links only.',
                self::zipNamesAfter('ignoring', $process),
            ),
            // Only ignore_empty lets a zip that could not read a file through.
            ...array_map(
                fn (string $name): string => $this->zipMemberPath($name, $workdir)." was left out: the project's account cannot read it.",
                self::zipNamesAfter('could not open for reading', $process),
            ),
        ];
    }

    /**
     * @throws ProblemException when there was nothing to archive or a file could not be read, which zip answers in
     *                          its own words with the command it ran
     */
    private function assertZipped(Process $process, string $path, ?string $fromDate, bool $ignoreEmpty, ?string $workdir, string $partial, string $zipPath): void
    {
        $code = $process->getExitCode();
        if ($code === 0 || ($ignoreEmpty && in_array($code, self::ZIP_EMPTY_EXIT_CODES, true))) {
            return;
        }
        $source = $this->homeRelativePath($path);
        if ($code === self::ZIP_NOTHING_TO_DO) {
            throw $fromDate !== null && $fromDate !== ''
                ? ProblemException::one('from_date', 'nothing_to_zip', "Nothing in {$source} changed on or after {$fromDate}, so there is nothing to archive.")
                : ProblemException::one('path', 'nothing_to_zip', "There is nothing to archive in {$source}.");
        }
        if ($code === self::ZIP_UNREADABLE) {
            $names = array_map(fn (string $name): string => $this->zipMemberPath($name, $workdir), self::zipNamesAfter('could not open for reading', $process));
            $shown = array_slice($names, 0, self::TAKEN_NAMES_SHOWN);

            throw ProblemException::one(
                'path',
                'unreadable_entries',
                "The project's account cannot read every file in {$source}, so no archive was made"
                    .($shown === [] ? '' : ' ('.implode(', ', $shown).(count($names) > count($shown) ? ', ...' : '').')')
                    .': change their permissions, or archive a folder without them.',
            );
        }
        try {
            $this->assertSucceeded($process);
        } catch (\Exception $e) {
            throw new \Exception(str_replace($this->homeRelativePath($partial), $this->homeRelativePath($zipPath), $e->getMessage()));
        }
    }

    private function placeArchive(string $partial, string $zipPath): void
    {
        $rename = $this->runAsAccount($this->commands()->renameOver($partial, $zipPath, $this->homeDirPath()));
        if ($rename->isSuccessful()) {
            return;
        }
        if ($this->isDirectory($zipPath)) {
            throw $this->zipPathIsAFolder($zipPath);
        }
        $this->assertSucceeded($rename);
    }

    private function zipPathIsAFolder(string $zipPath): ProblemException
    {
        return ProblemException::one('zip_path', 'is_a_directory', $this->homeRelativePath($zipPath).' is a folder: choose a file name for the archive.');
    }

    /**
     * The names zip printed after `$warning`, one per line: relative to the folder it ran in, or as it was given.
     *
     * @return list<string>
     */
    private static function zipNamesAfter(string $warning, Process $process): array
    {
        $pattern = '/zip warning: '.preg_quote($warning, '/').'\N*?: (\N+)$/m';
        preg_match_all($pattern, $process->getOutput()."\n".$process->getErrorOutput(), $matches);

        return array_values(array_unique($matches[1]));
    }

    private function zipMemberPath(string $name, ?string $workdir): string
    {
        $name = trim($name);

        return $this->homeRelativePath(str_starts_with($name, '/') || $workdir === null ? '/'.ltrim($name, '/') : rtrim($workdir, '/').'/'.$name);
    }

    /**
     * zip of a folder into an archive inside it meets the archive it is writing and exits non-zero after writing it.
     * Refused before anything is written.
     */
    private function refuseZipIntoItself(string $zipPath, string $path): void
    {
        $source = rtrim($path, '/');
        if (! self::isAtOrBelow(rtrim($zipPath, '/'), $source)) {
            return;
        }

        throw ProblemException::one(
            'zip_path',
            'destination_inside_source',
            'Cannot zip '.$this->homeRelativePath($source).' into an archive inside it: choose a zip_path outside it.',
        );
    }

    private function nothingToZip(string $path): ProblemException
    {
        return ProblemException::one('path', 'not_found', 'No file or folder at '.$this->homeRelativePath($path).'.');
    }

    /**
     * Extract a .zip, .tar.gz or .tgz, or .gz into $path: checked on a root-owned read-only copy and unpacked where no account
     * reaches, so no planted link is written through, then each top-level entry is renamed into $path, which must not hold it yet.
     *
     * @return list<string> what unzip warned about and extracted past, such as backslashes it read as folder separators
     */
    public function unzip(string $zipPath, string $path): array
    {
        $zipPath = $this->resolvePath($zipPath);
        $path = $this->resolvePath($path);
        $filename = basename($zipPath);
        $this->assertFieldInsideHome('zip_path', $zipPath);
        $this->assertFieldInsideHome('path', $path);
        $this->assertArchiveExists($zipPath);
        $format = self::unzipFormat($filename);
        $isZip = $format === 'zip';
        $isTar = $format === 'tar';

        $this->sweepStaleUnzipStages();
        $stageDir = $this->unzipStageRoot().'/'.bin2hex(random_bytes(8));
        $staged = $stageDir.'/'.$filename;
        $unpacked = $stageDir.'/unpacked';
        try {
            $this->stageReadOnlyCopy($zipPath, $stageDir, $staged);
            $this->assertArchiveIsSafe($zipPath, $staged, $isZip, $isTar);
            $this->makeUnpackDirectory($unpacked);
            $warnings = $this->unpack($zipPath, $staged, $unpacked, $isZip, $isTar);
            $this->moveUnpackedInto($unpacked, $path);
            $this->removeUnpackedGzip($zipPath, $path, $isZip || $isTar);

            return $warnings;
        } finally {
            $this->project->system()->runProcess(Privileged::files()->removeTree($stageDir));
        }
    }

    /**
     * The format the archive's name says; any other name is refused, as the archive deploy refuses one, rather than handed to gzip.
     *
     * @return 'zip'|'tar'|'gz'
     *
     * @throws ValidationException
     */
    private static function unzipFormat(string $filename): string
    {
        $name = strtolower($filename);
        foreach (self::UNZIP_FORMATS as $suffix => $format) {
            if (str_ends_with($name, $suffix)) {
                return $format;
            }
        }

        throw ValidationException::withMessages(['zip_path' => 'Unsupported archive format, expected .zip, .tar.gz, .tgz or .gz']);
    }

    /** A regular file, links followed, as the account that stages it sees it. */
    private function assertArchiveExists(string $zipPath): void
    {
        if ($this->resolvedFile($zipPath) === null) {
            throw ProblemException::one('zip_path', 'not_found', 'Archive not found: '.$this->homeRelativePath($zipPath));
        }
    }

    private function unzipStageRoot(): string
    {
        return $this->unzipStageRoot ?? $this->project->system()->homesDirPath().'/'.self::UNZIP_STAGE_NAME;
    }

    /** Best effort: a killed request skips its `finally`, and nothing else removes what it unpacked. */
    private function sweepStaleUnzipStages(): void
    {
        $this->project->system()->runProcess(Privileged::files()->removeEntriesOlderThan($this->unzipStageRoot(), self::UNZIP_STALE_MINUTES));
    }

    /**
     * Copy the archive into $stageDir and make it root-owned and read-only. Read as the account:
     * root's copy read what the home check, run as the account, could not see, such as an archive in ~/docker.
     */
    private function stageReadOnlyCopy(string $zipPath, string $stageDir, string $staged): void
    {
        $system = $this->project->system();
        $system->exec(Privileged::files()->makeDirectories($stageDir));
        $system->exec(Privileged::files()->changeOwner(implode(':', $this->accountIds()), $stageDir));
        $this->assertSucceeded($this->runAsAccount($this->commands()->copyArchiveToStage($zipPath, $staged, $this->homeDirPath())));
        $system->exec(Privileged::files()->changeOwner('root:root', $stageDir, $staged));
        $system->exec(Privileged::files()->changeMode('0755', $stageDir));
        $system->exec(Privileged::files()->changeMode('0444', $staged));
    }

    /**
     * The size limit and what a deploy refuses in an archive, refused here too.
     *
     * @throws ValidationException
     */
    private function assertArchiveIsSafe(string $zipPath, string $staged, bool $isZip, bool $isTar): void
    {
        $system = $this->project->system();
        try {
            if ($isZip || $isTar) {
                UploadedArchive::confinedForExtract($zipPath, $isZip)
                    ->assertSafeContents($staged, fn (array $argv): string => $system->exec($argv, [], 120));
            }
            self::assertUnpackedSizeWithin($zipPath, $staged, $isZip, $this->unzipMaxBytes);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            throw ValidationException::withMessages(['zip_path' => $e->getMessage()]);
        }
    }

    /** After the listing, as an archive deploy checks it, so an archive unzip cannot read is named by the listing's own error. */
    private static function assertUnpackedSizeWithin(string $zipPath, string $staged, bool $isZip, int $maxBytes): void
    {
        try {
            ArchiveUnpackedSize::assertWithin($staged, $isZip, $maxBytes);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException('Could not read '.basename($zipPath).': '.$e->getMessage(), 0, $e);
        }
    }

    /** The account's own directory inside the root-owned stage: the archive is unpacked as the account. */
    private function makeUnpackDirectory(string $unpacked): void
    {
        $system = $this->project->system();
        $system->exec(Privileged::files()->makeDirectory($unpacked));
        $system->exec(Privileged::files()->changeOwner(implode(':', $this->accountIds()), $unpacked));
    }

    /**
     * unzip's warning exit is an extraction it finished, which the broker answers as 0; any other exit fails.
     *
     * @return list<string> unzip's warnings, naming the archive by its own name rather than its staged copy
     */
    private function unpack(string $zipPath, string $staged, string $unpacked, bool $isZip, bool $isTar): array
    {
        $archive = UploadedArchive::confinedForExtract($zipPath, $isZip);
        $extraction = $this->extract($staged, $unpacked, $isZip, $isTar);
        $this->assertUnpacked($archive, $extraction, $staged);

        return $archive->extractionWarnings($extraction, $staged);
    }

    /**
     * An archive its extractor could not unpack is refused like one the checks refuse, by its own name rather than its staged copy.
     *
     * @throws ValidationException
     */
    private function assertUnpacked(UploadedArchive $archive, Process $extraction, string $staged): void
    {
        try {
            $archive->assertExtracted($extraction, $staged);
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['zip_path' => $e->getMessage()]);
        }
    }

    /** A plain .gz unpacks to its own name without the `.gz`. */
    private function extract(string $staged, string $unpacked, bool $isZip, bool $isTar): Process
    {
        if ($isZip) {
            return $this->runAsAccount($this->commands()->unzipInto($staged, $unpacked));
        }
        if ($isTar) {
            return $this->runAsAccount($this->commands()->untarInto($staged, $unpacked));
        }

        return $this->runAsAccount($this->commands()->gunzipTo($staged, $unpacked.'/'.substr(basename($staged), 0, -strlen('.gz'))));
    }

    /**
     * Never over something already there: a rename would replace it, and a merge would follow
     * any link the account planted in the destination.
     */
    private function moveUnpackedInto(string $unpacked, string $path): void
    {
        $process = $this->runAsAccount($this->commands()->moveUnpackedInto($unpacked, $this->homeDirPath(), $path));
        $refusal = $this->moveRefusal($process, $path);
        if ($refusal !== null) {
            throw $refusal;
        }
        $this->assertSucceeded($process);
    }

    private function moveRefusal(Process $move, string $path): ?ProblemException
    {
        return match ($move->getExitCode()) {
            self::MOVE_TAKEN_EXIT_CODE => $this->destinationTaken($path, explode("\0", rtrim($move->getOutput(), "\0"))),
            self::MOVE_RACED_EXIT_CODE => $this->destinationTakenDuringMove($path, rtrim($move->getOutput(), "\0")),
            self::MOVE_READ_ONLY_EXIT_CODE => $this->unwritableFolder($move->getOutput()),
            self::CONFINE_OUTSIDE_EXIT_CODE => $this->outsideHome('path', $move),
            default => null,
        };
    }

    private function destinationTakenDuringMove(string $path, string $name): ProblemException
    {
        return ProblemException::conflict(
            'path',
            'destination_exists',
            "{$name} could not be moved into ".$this->homeRelativePath($path).': an entry of that name appeared there while the archive '
                .'was being extracted. Entries extracted before it stay in place: extract into a folder that does not hold them.',
        );
    }

    /** @param list<string> $names */
    private function destinationTaken(string $path, array $names): ProblemException
    {
        $shown = implode(', ', array_slice($names, 0, self::TAKEN_NAMES_SHOWN));
        $more = count($names) > self::TAKEN_NAMES_SHOWN ? ', ...' : '';

        return ProblemException::conflict(
            'path',
            'destination_exists',
            $this->homeRelativePath($path).' already holds '.count($names).' of the entries the archive unpacks to '
                ."({$shown}{$more}). Nothing was extracted: extract into a folder that does not hold them.",
        );
    }

    /** gunzip's own result: the `.gz` is removed when it was already in the target directory. */
    private function removeUnpackedGzip(string $zipPath, string $path, bool $isArchive): void
    {
        if (! $isArchive && $zipPath === rtrim($path, '/').'/'.basename($zipPath)) {
            $this->runAsAccount($this->commands()->removeEntry($zipPath, false));
        }
    }

    /**
     * The entry itself may be a link pointing anywhere: rm removes the link, and a link
     * whose target is gone is still there to remove. An entry in a folder the account cannot
     * write to is refused before rm runs, so nothing inside a directory is removed either. A trailing slash is dropped:
     * with it rm follows a link to a folder and empties the folder.
     */
    public function remove(string $path, bool $recursive = false): void
    {
        $path = rtrim($this->resolvePath($path), '/');
        $this->assertInsideHome([], [$path]);
        $type = $this->assertRemovable($path, $recursive);
        if ($type === 'dir' && $this->removeLeftDomainFolder($path)) {
            return;
        }

        $process = $this->runAsAccount($this->commands()->removeEntry($path, $recursive));
        if ($process->getExitCode() === self::WRITE_UNWRITABLE_EXIT_CODE) {
            throw $this->unwritableFolderFor($path, 'removed', $process->getOutput());
        }
        $unwritable = self::folderRmCouldNotUnlinkFrom($process->getErrorOutput());
        if (! $process->isSuccessful() && $unwritable !== null) {
            throw $this->unwritableFolderFor($path, 'removed', $unwritable);
        }
        $this->assertSucceeded($process);
    }

    /** The folder of the first entry rm was denied, as `rm: cannot remove '<path>': Permission denied` names it. */
    private static function folderRmCouldNotUnlinkFrom(string $stderr): ?string
    {
        if (preg_match("/cannot remove '(.+?)': Permission denied/", $stderr, $m) !== 1) {
            return null;
        }

        return dirname($m[1]);
    }

    /**
     * The home is root's, so the account cannot remove a folder directly in it. A domain delete leaves its
     * `/<domain>` folder there for the user to remove; root removes it once no domain of the project uses it.
     */
    private function removeLeftDomainFolder(string $path): bool
    {
        $path = rtrim($path, '/');
        $name = basename($path);
        if (rtrim(dirname($path), '/') !== rtrim($this->homeDirPath(), '/') || ! self::looksLikeDomain($name)) {
            return false;
        }

        return VhostLock::run(function () use ($path, $name): bool {
            if ($this->folderUsedByDomain($name)) {
                return false;
            }
            $this->project->system()->exec(Privileged::files()->removeTree($path));

            return true;
        });
    }

    private static function looksLikeDomain(string $name): bool
    {
        return preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/i', $name) === 1;
    }

    private function folderUsedByDomain(string $name): bool
    {
        $user = $this->project->model();
        if (strcasecmp((string) $user->domain, $name) === 0) {
            return true;
        }
        foreach ($user->domains()->get() as $domain) {
            $root = explode('/', ltrim($domain->getDocumentRoot(), '/'))[0];
            if (strcasecmp($domain->domain, $name) === 0 || strcasecmp($root, $name) === 0) {
                return true;
            }
        }

        return false;
    }

    /** rm -f is silent about a missing path, and answers a bare "Is a directory" without -r. */
    private function assertRemovable(string $path, bool $recursive): string
    {
        $type = $this->entryType($path);
        if ($type === 'missing') {
            throw new NotFoundException("No such file or directory: {$path}");
        }
        if ($type === 'dir' && ! $recursive) {
            throw ValidationException::withMessages([
                'recursive' => 'The path is a directory. Set recursive to true to delete it and everything in it.',
            ]);
        }

        return $type;
    }

    /** Megabytes under $directory, without the DinD data-root. */
    public function diskUsage(string $directory = '/'): int
    {
        $path = $this->resolvePath($directory);

        // A folder the account cannot read is left out of the total, not a failure of the count.
        return (int) DiskUsage::total($this->runAsAccount($this->commands()->diskUsageExcluding($path, $this->dockerDataRoot())));
    }

    /**
     * Bytes the inner Docker's json-file container logs take, rotated ones included; 0 before the containers directory
     * exists. Their ~/docker counts for the quota but not diskUsage(); root-owned, so read as root, following no link.
     */
    public function containerLogBytes(): int
    {
        $dir = $this->dockerDataRoot().'/containers';
        $process = $this->project->system()->runProcess(Privileged::files()->containerLogSizes($dir));
        $bytes = 0;
        foreach (explode("\n", $process->getOutput()) as $line) {
            if (ctype_digit($line)) {
                $bytes += (int) $line;
            }
        }

        return $bytes;
    }

    /**
     * ~/docker, the DinD data-root: root-owned 0700, unreadable as the account, and
     * engine images and build cache rather than the project's own files.
     */
    private function dockerDataRoot(): string
    {
        return rtrim($this->homeDirPath(), '/').'/docker';
    }

    public function moveDirectoryContents(string $source, string $dest, bool $override = true): void
    {
        $sourceDir = rtrim($this->resolvePath($source), '/');
        $destDir = rtrim($this->resolvePath($dest), '/');
        $this->assertInsideHome([$sourceDir, $destDir]);
        $this->refuseMoveContentsIntoItself($sourceDir, $destDir);
        if (! $this->isDirectory($destDir)) {
            throw new \Exception('Destination directory does not exist');
        }
        $this->refuseMoveContentsOfAFile($sourceDir);

        $process = $this->runAsAccount($this->commands()->moveEntriesInto($sourceDir, $destDir, $override, $this->homeDirPath()));
        if (! $process->isSuccessful() && self::ranIntoTheQuota($process)) {
            throw ProblemException::one('dest_path', self::QUOTA_EXCEEDED, "The project has reached its disk space or file limit, so nothing was moved: free some space or raise the project's limits.");
        }
        $this->assertSucceeded($process);
    }

    /**
     * A file has no contents to move: `find` lists no child of it, so nothing moved and the request answered success.
     * Refused on its field, as a destination inside the source is.
     */
    private function refuseMoveContentsOfAFile(string $sourceDir): void
    {
        if ($this->entryType($sourceDir) !== 'file') {
            return;
        }

        throw ProblemException::one(
            'source_path',
            'source_not_a_directory',
            $this->homeRelativePath($sourceDir).' is a file: move-contents moves what a folder holds; choose a folder.',
        );
    }

    /**
     * `mv` moves every other entry into a folder below the source before it fails on that folder itself. Refused
     * before anything is moved, as cp() is.
     */
    private function refuseMoveContentsIntoItself(string $sourceDir, string $destDir): void
    {
        if (! self::isAtOrBelow($destDir, $sourceDir)) {
            return;
        }

        throw ProblemException::one(
            'dest_path',
            'destination_inside_source',
            'Cannot move the contents of '.$this->homeRelativePath($sourceDir).' into itself: choose a destination outside it.',
        );
    }

    /**
     * Download $url into $destinationDir as the account. The body lands in a partial file beside the
     * destination and is moved there once complete, so a transfer cut off at the size limit leaves nothing behind.
     */
    public function fetch(string $url, string $destinationDir, ?string $filename = null): void
    {
        $this->assertFetchableScheme($url);

        $filename ??= $this->filenameFromUrl($url);
        if ($this->filenameIsUnsafe($filename)) {
            throw new \Exception('Invalid filename');
        }

        $dir = rtrim($this->resolvePath($destinationDir), '/');
        $this->assertInsideHome([$dir.'/'.$filename]);
        if (! $this->isDirectory($dir)) {
            throw new \Exception('Destination directory does not exist');
        }

        $partial = $dir.'/.pa-fetch-'.bin2hex(random_bytes(6)).'.part';
        try {
            $this->download($url, $partial);
            $this->assertSucceeded($this->runAsAccount($this->commands()->renameOver($partial, $dir.'/'.$filename, $this->homeDirPath())));
        } finally {
            $this->runAsAccount($this->commands()->removeFile($partial));
        }
    }

    /** Checked before the destination is touched: `file://` must not create a file. */
    private function assertFetchableScheme(string $url): void
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new \Exception('Only http and https URLs can be fetched');
        }
    }

    /**
     * $url into $destination, as the account. Redirects are followed here, not by curl -L, so every
     * hop is checked against OutboundUrl: a public URL may redirect to the metadata service.
     */
    private function download(string $url, string $destination): void
    {
        $current = $url;

        for ($hop = 0; $hop <= OutboundUrl::MAX_REDIRECTS; $hop++) {
            $this->assertOutboundAllowed($current);

            $process = $this->runAsAccount($this->commands()->download($current, $destination, $this->fetchMaxBytes, $this->outboundPin($current), $this->homeDirPath()));
            if (self::refusedOutsideHome($process)) {
                throw $this->outsideHome('path', $process);
            }
            $status = (int) trim($process->getOutput());

            if ($this->isRedirect($status)) {
                $current = $this->redirectTarget($current, $status);

                continue;
            }

            $this->assertDownloaded($process, $current, $status);

            return;
        }

        throw new \Exception("Fetching {$url} followed more than ".OutboundUrl::MAX_REDIRECTS.' redirects');
    }

    /** A 3xx is not an error to curl -f. */
    private function isRedirect(int $status): bool
    {
        return $status >= 300 && $status < 400;
    }

    private function redirectTarget(string $url, int $status): string
    {
        $location = $this->redirectLocation($url);
        if ($location === null) {
            throw new \Exception("Fetching {$url} answered HTTP {$status} with no Location");
        }

        return OutboundUrl::absoluteUrl($url, $location);
    }

    private function assertDownloaded(Process $process, string $url, int $status): void
    {
        $code = (int) $process->getExitCode();
        if ($code === self::CURL_FILE_TOO_LARGE) {
            throw new \Exception('The file at '.$url.' is larger than the '.intdiv($this->fetchMaxBytes, 1048576).' MB limit');
        }
        if ($code !== 0) {
            throw DownloadFailure::problem($code, $url, $status);
        }
    }

    /** A seam for tests that fetch from a local fixture server. */
    protected function assertOutboundAllowed(string $url): void
    {
        OutboundUrl::assertAllowed($url);
    }

    /** @see assertOutboundAllowed() */
    protected function outboundPin(string $url): ?string
    {
        return OutboundUrl::pin($url);
    }

    /**
     * Asks curl for a redirect's Location without a body, pinned to the address that was checked.
     */
    private function redirectLocation(string $url): ?string
    {
        $location = trim($this->runAsAccount($this->commands()->redirectLocation($url, $this->outboundPin($url)))->getOutput());

        return $location === '' ? null : $location;
    }

    public function chmod(string $path, string $mode): void
    {
        if (! preg_match('/\A[0-7]{3,4}\z/', $mode)) {
            throw new \Exception('Invalid mode');
        }

        $path = $this->resolvePath($path);
        $this->assertInsideHome([$path]);
        $process = $this->runAsAccount($this->commands()->setMode($path, $mode));
        // A missing path is the 404 every other file route answers, not chmod's own text and exit code.
        if (! $process->isSuccessful() && str_contains($process->getErrorOutput(), 'No such file or directory')) {
            throw new NotFoundException("No such file or directory: {$path}");
        }
        $this->assertSucceeded($process);
    }

    /**
     * As the project user by uid and gid, since its passwd entry is not in the core container.
     *
     * @param  list<string>  $argv
     */
    private function runAsAccount(array $argv): Process
    {
        return $this->project->system()->runProcess($argv);
    }

    private function commands(): AccountFileManager
    {
        return Privileged::accountFileManager(...$this->accountIds());
    }

    /** @return array{0: int, 1: int} the uid and gid file commands run as */
    public function accountIds(): array
    {
        return $this->project->model()->linuxIds();
    }

    /**
     * Refuse a path that leaves the home once links are followed: commands run as the account but in the engine's
     * container, where a planted link would take a write anywhere the uid can write; checked as the account, as it sees.
     *
     * @param  list<string>  $paths  every symlink followed, the last one too
     * @param  list<string>  $entries  the last component is the entry itself
     *                                 (what rm removes, what mv and cp take)
     */
    private function assertInsideHome(array $paths, array $entries = [], string $field = 'path'): void
    {
        $process = $this->confine($paths, $entries);
        if ($process->getExitCode() === self::CONFINE_OUTSIDE_EXIT_CODE) {
            throw $this->outsideHome($field, $process);
        }
        $this->assertSucceeded($process);
    }

    /** A path through a link out of the home is a refusal on the field that named it, not a bad request. */
    private function assertFieldInsideHome(string $field, string $path): void
    {
        $this->assertInsideHome([$path], [], $field);
    }

    /**
     * The write, mkdir, move, copy, rename and download scripts enter the folder they work in from the home and refuse,
     * as the confinement check does, one a link took out of it since that check.
     */
    private static function refusedOutsideHome(Process $process): bool
    {
        return $process->getExitCode() === self::CONFINE_OUTSIDE_EXIT_CODE
            && str_contains($process->getErrorOutput(), 'resolves outside the project home');
    }

    /** What the script that refused the path said of it. */
    private function outsideHome(string $field, Process $refusal): ProblemException
    {
        return ProblemException::one($field, 'outside_home', trim($refusal->getErrorOutput()));
    }

    /**
     * @param  list<string>  $paths  every symlink followed, the last one too
     * @param  list<string>  $entries  the last component is the entry itself
     */
    private function confine(array $paths, array $entries = []): Process
    {
        $args = [
            ...array_map(fn (string $p): string => 'F:'.$p, $paths),
            ...array_map(fn (string $p): string => 'E:'.$p, $entries),
        ];

        return $this->runAsAccount($this->commands()->confine($this->homeDirPath(), $args));
    }

    /**
     * What is at $path, asked as the account like the command it guards: the
     * engine's PHP is another user and cannot enter the account's private directories.
     *
     * @return 'missing'|'dangling'|'dir'|'dir-link'|'file'
     */
    private function entryType(string $path): string
    {
        $process = $this->runAsAccount($this->commands()->entryType($path));
        $this->assertSucceeded($process);
        $type = trim($process->getOutput());

        return in_array($type, ['missing', 'dangling', 'dir', 'dir-link', 'file'], true)
            ? $type
            : throw new \RuntimeException("Cannot tell what {$path} is: {$type}");
    }

    private function isDirectory(string $path): bool
    {
        return in_array($this->entryType($path), ['dir', 'dir-link'], true);
    }

    /**
     * @param  list<int>  $allowedExitCodes
     */
    private function assertSucceeded(Process $process, array $allowedExitCodes = [0]): void
    {
        $code = $process->getExitCode();
        if (in_array($code, $allowedExitCodes, true)) {
            return;
        }
        if (self::refusedOutsideHome($process)) {
            throw $this->outsideHome('path', $process);
        }

        $message = self::briefly($this->withHomeRelativePaths($process->getErrorOutput() ?: $process->getOutput()));
        throw new \Exception("{$message} (exit code {$code})");
    }

    /**
     * A refusal cut to its first lines, each of bounded length: mv or cp print a line for every entry they failed on,
     * and a path in one can be 4 KB long.
     */
    private static function briefly(string $message): string
    {
        $lines = preg_split('/\R/', trim($message)) ?: [];
        $kept = array_map(
            static fn (string $line): string => mb_strlen($line) > self::REFUSAL_LINE_CHARS
                ? mb_substr($line, 0, intdiv(self::REFUSAL_LINE_CHARS, 2)).' … '.mb_substr($line, -intdiv(self::REFUSAL_LINE_CHARS, 2))
                : $line,
            array_slice($lines, 0, self::REFUSAL_LINES),
        );
        $more = count($lines) - count($kept);

        return implode("\n", $kept).($more > 0 ? "\n… and {$more} more lines" : '');
    }

    /**
     * A command's refusal names the paths it was given, which are the host's: answered as every file route names them,
     * home-relative, so where the account's home sits on the host stays out of the answer.
     */
    private function withHomeRelativePaths(string $message): string
    {
        $home = preg_quote(rtrim($this->homeDirPath(), '/'), '#');

        return (string) preg_replace(["#{$home}/#", "#{$home}(?![^\\s'\":,)])#"], ['/', '/'], $message);
    }

    private function filenameFromUrl(string $url): string
    {
        $filename = basename((string) parse_url($url, PHP_URL_PATH));
        if ($filename === '' || $filename === '/' || $filename === '.' || $filename === '..') {
            throw new \Exception('Could not determine destination filename from URL; provide filename explicitly');
        }

        return $filename;
    }

    private function filenameIsUnsafe(string $filename): bool
    {
        return $filename === ''
            || $filename === '.'
            || $filename === '..'
            || str_contains($filename, '/')
            || str_contains($filename, '\\');
    }

    private static function sanitizePath(string $path): string|false
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return false;
        }
        $validParts = [];
        $parts = explode('/', $path);
        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if (count($validParts) < 1) {
                    return false;
                }
                array_pop($validParts);

                continue;
            }
            $validParts[] = $part;
        }

        return implode('/', $validParts);
    }
}
