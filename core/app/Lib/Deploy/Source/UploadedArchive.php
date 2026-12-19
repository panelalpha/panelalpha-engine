<?php

namespace App\Lib\Deploy\Source;

use App\Exceptions\DockerErrorException;
use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\System\Privileged;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

/**
 * An uploaded archive proven inside the account's home and of a supported format before any tar or unzip sees it.
 * Pure; contents are {@see ArchiveSafety}'s, and root never parses the account's bytes.
 */
final class UploadedArchive
{
    private const BROKER_DESCRIPTOR = '~/proc/self/fd/\d+~';

    /** How many of an extractor's lines a failure quotes: one per member can be tens of thousands. */
    private const FAILURE_LINES_SHOWN = 10;

    private const OUT_OF_SPACE = 'the account ran out of disk space or reached its file (inode) limit while extracting. '
        .'Free some space or files, or raise the limit, and try again.';

    /** What zipinfo answers, exiting 1, for a zip whose central directory lists no member. */
    private const ZIPINFO_EMPTY = 'Empty zipfile.';

    /** What zipinfo warns, exiting 1, for a member whose path is 4096 bytes or more: a valid zip no Linux path can hold. */
    private const ZIPINFO_PATH_TOO_LONG = 'filename too long--truncating';

    private function __construct(
        /** The archive's resolved absolute path, inside the account home. */
        public readonly string $path,
        public readonly bool $isZip,
        /** A deploy needs a file to deploy; an extraction into the home unpacks folders as they are. */
        private readonly bool $forDeploy = true,
    ) {}

    /**
     * @param  string  $zipPath  as the caller gave it: absolute, or relative to
     *                           the account home
     * @param  string  $homeDir  the account home, without a trailing slash
     * @param  callable(string): ?string  $locate  where the regular file at a path
     *                                             lands, every link followed, as the
     *                                             account sees it; null when there is none
     *
     * @throws InvalidArgumentException when the path escapes the home or the
     *                                  format is not one we extract
     */
    public static function inHome(string $zipPath, string $homeDir, callable $locate): self
    {
        $home = rtrim($homeDir, '/');
        $zipPath = self::anchoredInHome($zipPath, $home);
        $real = $locate($zipPath);
        if ($real === null) {
            throw new InvalidArgumentException("Archive not found: {$zipPath}");
        }
        self::assertLandsInHome($real, $home);

        return new self($real, self::formatOf($real));
    }

    private static function anchoredInHome(string $zipPath, string $home): string
    {
        if (! str_starts_with($zipPath, $home.'/') && $zipPath !== $home) {
            return $home.'/'.ltrim($zipPath, '/');
        }

        return $zipPath;
    }

    /** Judged by where the path lands, so a symlink out of the home is caught rather than by how it is spelled. */
    private static function assertLandsInHome(string $real, string $home): void
    {
        if (! str_starts_with($real, $home.'/')) {
            throw new InvalidArgumentException('Archive path is outside the user home directory.');
        }
    }

    /** A path the caller has already confined to the home, as the account. */
    public static function confined(string $path, bool $isZip): self
    {
        return new self($path, $isZip);
    }

    /** As {@see confined()}, for unpacking into the home rather than deploying. */
    public static function confinedForExtract(string $path, bool $isZip): self
    {
        return new self($path, $isZip, forDeploy: false);
    }

    /**
     * Every {@see ArchiveSafety} check on the staged copy, each listing run through $run. The mode listing
     * serves four checks: where a zip's backslashes separate folders, member types, symlink targets and the claimed size.
     *
     * @param  callable(list<string>): string  $run
     * @return list<string> the members
     */
    public function assertSafeContents(string $staged, callable $run): array
    {
        $this->assertFormatMatchesName($staged);
        $listed = ArchiveSafety::names($this->listing($staged, $this->listNamesArgv($staged), $run));
        $members = $this->isZip ? $listed : ArchiveSafety::unescapeTarNames($listed);
        $this->assertHoldsAFile($members);
        ArchiveSafety::assertSafeNames($members, backslashSeparates: $this->isZip);
        $this->assertUnpackedNamesTheFileManagerOpens($members);
        $modes = $this->listing($staged, $this->listModesArgv($staged), $run);
        if ($this->isZip) {
            ArchiveSafety::assertUnzipKeepsNames($members);
            ArchiveSafety::assertZipNamesUnique($members);
            ArchiveSafety::assertZipNamesHaveNoNul($staged);
            ArchiveSafety::assertBackslashesSeparateFolders($modes, $members);
        }
        if (! $this->isZip) {
            ArchiveSafety::assertTarHardLinksStayInside($modes, $listed);
        }
        ArchiveSafety::assertRegularMembersOnly($modes, hardLinksChecked: ! $this->isZip);
        $links = $this->linkTargets($staged, $modes, $listed, $run);
        ArchiveSafety::assertLinksStayInside($links, $members);
        $this->assertLinksStayInsideTheDeployedFolder($links, $members);
        ArchiveSafety::assertUncompressedSizeWithin($modes, archiveBytes: (int) @filesize($staged));

        return $members;
    }

    /**
     * Unpacked into the home, a name the file manager refuses could never be opened or removed there. A deploy keeps
     * such names, as macOS writes `Icon\r` into a folder with a custom icon.
     *
     * @param  list<string>  $members
     */
    private function assertUnpackedNamesTheFileManagerOpens(array $members): void
    {
        if (! $this->forDeploy) {
            ArchiveSafety::assertNamesTheFileManagerOpens($members);
        }
    }

    /**
     * A deploy unwraps an archive's only folder into ~/project ({@see ProjectArchive}), one level up from where the
     * archive's own root put it, so a link must also stay inside that folder or it points out of ~/project.
     *
     * @param  array<string, string>  $links
     * @param  list<string>  $members
     */
    private function assertLinksStayInsideTheDeployedFolder(array $links, array $members): void
    {
        $folder = $this->forDeploy && $links !== [] ? ProjectArchive::singleFolderOf($members) : null;
        if ($folder === null) {
            return;
        }
        $targets = [];
        foreach ($links as $link => $target) {
            foreach (ProjectArchive::below($folder, [(string) $link]) as $relative) {
                $targets[$relative] = $target;
            }
        }
        ArchiveSafety::assertLinksStayInside($targets, ProjectArchive::below($folder, $members));
    }

    /**
     * An archive of nothing, or of folders only, would replace the project with an empty tree: refused before anything
     * is unpacked, as an empty upload is the account's to fix, rather than failing later with nothing to detect.
     *
     * @param  list<string>  $members
     *
     * @throws InvalidArgumentException
     */
    private function assertHoldsAFile(array $members): void
    {
        if (! $this->forDeploy) {
            if ($members === []) {
                throw $this->emptyArchive();
            }

            return;
        }
        foreach ($members as $member) {
            if (! str_ends_with($member, '/')) {
                return;
            }
        }

        throw $this->emptyArchive();
    }

    private function emptyArchive(): InvalidArgumentException
    {
        if (! $this->forDeploy) {
            return new InvalidArgumentException('The archive '.$this->name().' is empty: it holds no file or folder to extract.');
        }

        return new InvalidArgumentException(
            'The archive '.$this->name().' '.DeployFailureExplainer::EMPTY_ARCHIVE.'. Upload a .zip or .tar.gz of the project\'s files and deploy again.'
        );
    }

    /**
     * A listing that fails names the archive rather than its staged copy. The tool refusing the file, as it does an empty
     * upload, a corrupt zip or another format under a .zip name, is the archive's fault and refused like every other
     * check here, so the deploy answers 422 on zip_path with nothing replaced; a timeout or a Docker fault stays ours.
     * zipinfo refuses to list a zip of no member at all (`Empty zipfile.`), which is refused as empty, and a member path
     * of 4096 bytes or more (`filename too long--truncating`), which is refused as too long rather than as damaged.
     *
     * @param  list<string>  $argv
     * @param  callable(list<string>): string  $run
     *
     * @throws InvalidArgumentException when the tool cannot read the archive
     * @throws RuntimeException when the listing could not run
     */
    private function listing(string $staged, array $argv, callable $run): string
    {
        try {
            return $run($argv);
        } catch (DockerErrorException|ProcessException $e) {
            throw new RuntimeException('Could not read '.$this->name().': '.implode(' ', $this->said($e->getMessage(), $staged)), 0, $e);
        } catch (\Exception $e) {
            $said = $this->said($e->getMessage(), $staged);
            if ($this->isZip && in_array(self::ZIPINFO_EMPTY, $said, true)) {
                throw $this->emptyArchive();
            }
            if ($this->isZip && self::warnedPathTooLong($said)) {
                throw new InvalidArgumentException(ArchiveSafety::PATH_TOO_LONG_MESSAGE, 0, $e);
            }

            throw new InvalidArgumentException($this->unreadable($said), 0, $e);
        }
    }

    /** @param  list<string>  $said */
    private static function warnedPathTooLong(array $said): bool
    {
        foreach ($said as $line) {
            if (str_contains($line, self::ZIPINFO_PATH_TOO_LONG)) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<string>  $said  what the listing tool printed, the archive named by its own name */
    private function unreadable(array $said): string
    {
        $format = $this->isZip ? '.zip' : '.tar.gz';
        $tool = $this->isZip ? 'unzip' : 'tar';
        $sentence = 'Could not read '.$this->name().': '.DeployFailureExplainer::UNREADABLE_ARCHIVE." {$format} archive. "
            ."Create the {$format} archive again and upload it.";

        return $said === [] ? $sentence : $sentence." {$tool} said: ".implode(' ', $said);
    }

    /**
     * The other supported format under this one's name is refused as that, before a tool reads it: gzip unpacks the
     * first member of a zip, so a zip named .tar.gz would list no file and read as empty.
     *
     * @throws InvalidArgumentException
     */
    private function assertFormatMatchesName(string $staged): void
    {
        $handle = @fopen($staged, 'rb');
        if ($handle === false) {
            return;
        }
        $head = (string) fread($handle, 4);
        fclose($handle);

        $actual = match (true) {
            str_starts_with($head, "PK\x03\x04"), str_starts_with($head, "PK\x05\x06") => '.zip',
            str_starts_with($head, "\x1f\x8b") => '.tar.gz',
            default => null,
        };
        $named = $this->isZip ? '.zip' : '.tar.gz';
        if ($actual === null || $actual === $named) {
            return;
        }

        throw new InvalidArgumentException(
            'Could not read '.$this->name().': '.DeployFailureExplainer::UNREADABLE_ARCHIVE." {$named} archive. "
            ."It is a {$actual} archive under a {$named} name: upload it with a {$actual} name."
        );
    }

    /**
     * Each symlink member's target: tar prints it in the listing, zip stores
     * it as the member's contents.
     *
     * @param  list<string>  $names  as listed, so a tar name is still escaped
     * @param  callable(list<string>): string  $run
     * @return array<string, string>
     */
    private function linkTargets(string $staged, string $modes, array $names, callable $run): array
    {
        if (! $this->isZip) {
            return ArchiveSafety::tarLinks($modes, $names);
        }
        $links = [];
        foreach (ArchiveSafety::zipLinkNames($modes, $names) as $name) {
            $links[$name] = $run($this->readMemberArgv($staged, $name));
        }

        return $links;
    }

    public function stagedName(): string
    {
        return $this->isZip ? 'archive.zip' : 'archive.tar.gz';
    }

    /**
     * Members of the archive, one per line, for {@see ArchiveSafety}: tar is told its quoting style, so a
     * newline in a name stays escaped as {@see ArchiveSafety::unescapeTarNames()} reads it.
     *
     * @return list<string>
     */
    public function listNamesArgv(string $staged): array
    {
        return $this->isZip
            ? self::unzipCommand('-Z1', self::stagedPath($staged))
            : self::tarCommand('-tzf', $staged);
    }

    /**
     * The same listing with modes, so a device node or a symlink is refused
     * before extraction rather than after.
     *
     * @return list<string>
     */
    public function listModesArgv(string $staged): array
    {
        return $this->isZip
            ? self::unzipCommand('-Z', self::stagedPath($staged))
            : self::tarCommand('-tvzf', $staged);
    }

    /**
     * One zip member's contents on stdout: a symlink's target. unzip reads
     * the name as a pattern, so a name with a wildcard in it is refused.
     *
     * @return list<string>
     */
    public function readMemberArgv(string $staged, string $name): array
    {
        if (strpbrk($name, '*?[]\\') !== false) {
            throw new InvalidArgumentException('Archive contains a symbolic link, which could redirect extraction outside the project directory.');
        }

        return self::unzipCommand('-p', self::stagedPath($staged), self::memberName($name));
    }

    /**
     * Extracts as the account by uid/gid through `setpriv`, its passwd entry being host-only, restoring no
     * owner; unzip writes the names `unzip -Z1` lists, a Unicode Path field included, so the checks see them.
     *
     * @return list<string>
     */
    public function extractArgv(int $uid, int $gid, string $staged, string $into): array
    {
        return $this->isZip
            ? Privileged::account()->extractZip($uid, $gid, $staged, $into)
            : Privileged::account()->extractTar($uid, $gid, $staged, $into);
    }

    /**
     * unzip's warning exit is a finished extraction, which the broker answers as 0; any other is not.
     *
     * @param  string  $staged  the copy the extractor read, which it names by this path unless the broker opened it as /proc/self/fd/N
     *
     * @throws RuntimeException what the extractor said, about the archive by its name
     */
    public function assertExtracted(Process $extraction, string $staged): void
    {
        if ($extraction->isSuccessful()) {
            return;
        }
        $said = $this->said($extraction->getErrorOutput(), $staged) ?: $this->said($extraction->getOutput(), $staged);
        if (self::ranOutOfSpace($said)) {
            throw new RuntimeException('Could not unpack '.$this->name().': '.self::OUT_OF_SPACE);
        }
        $shown = array_slice($said, 0, self::FAILURE_LINES_SHOWN);
        $more = count($said) - count($shown);

        throw new RuntimeException('Could not unpack '.$this->name().': '.implode(' ', $shown).($more > 0 ? " (and {$more} more lines)" : ''));
    }

    /**
     * The extractor ran out of room: unzip says `write error (disk full?)` and then asks whether to continue, tar and
     * unzip print one "Disk quota exceeded" line per member they could not write, which is the same error for the
     * account's disk space and its file (inode) limit.
     *
     * @param  list<string>  $said
     */
    private static function ranOutOfSpace(array $said): bool
    {
        foreach ($said as $line) {
            if (preg_match('/Disk quota exceeded|No space left on device|write error \(disk full\?\)/i', $line) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * What unzip warned about while it extracted, such as backslashes it read as folder separators, a line each.
     * tar's are left out: it warns once per member about each macOS extended header it ignores.
     *
     * @param  string  $staged  the copy unzip extracted, which it names by this path unless the broker opened it as /proc/self/fd/N
     * @return list<string>
     */
    public function extractionWarnings(Process $extraction, string $staged): array
    {
        return $this->isZip ? $this->said($extraction->getErrorOutput(), $staged) : [];
    }

    /**
     * An extractor's lines with the archive named where they name the staged copy, by its path or as the /proc/self/fd/N
     * the broker hands it; the extractor runs inside the extract directory, so the members it names are relative.
     *
     * @return list<string>
     */
    private function said(string $output, string $staged): array
    {
        $named = (string) preg_replace(self::BROKER_DESCRIPTOR, $this->name(), str_replace($staged, $this->name(), $output));
        $lines = array_map(
            static fn (string $line): string => trim((string) preg_replace('/\s+/', ' ', $line)),
            preg_split('/\R/', $named) ?: []
        );

        return array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
    }

    private function name(): string
    {
        return basename($this->path);
    }

    /**
     * unzip in a UTF-8 locale, whatever the caller's: in the C locale PHP-FPM runs in, it lists and writes
     * every non-ASCII name of a `zip -r` archive as `#Uxxxx`. Every listing and the extraction share it.
     *
     * @return list<string>
     */
    public static function unzipCommand(string ...$arguments): array
    {
        return ['env', 'LC_ALL=C.UTF-8', 'unzip', ...$arguments];
    }

    /**
     * Run after {@see extractArgv()}: modes as a git checkout gives them (0644/0755), since a
     * member's own mode (zipfile.writestr() writes 0600) would hide it from detection.
     *
     * @return list<string>
     */
    public function normaliseModesArgv(int $uid, int $gid, string $dir): array
    {
        return Privileged::account()->normaliseModes($uid, $gid, $dir);
    }

    /** @return list<string> */
    private static function tarCommand(string $listing, string $staged): array
    {
        return ['tar', '--quoting-style=escape', $listing, self::stagedPath($staged)];
    }

    /** Absolute, so neither tool can read it as an option. */
    private static function stagedPath(string $staged): string
    {
        if (! str_starts_with($staged, '/') || preg_match('~[\x00\n\r]~', $staged) === 1) {
            throw new InvalidArgumentException('Refusing staged archive path '.json_encode($staged, JSON_UNESCAPED_SLASHES));
        }

        return $staged;
    }

    /** unzip reads `-d` or `-x` after the archive as options too. */
    private static function memberName(string $name): string
    {
        if (str_starts_with($name, '-') || preg_match('~[\x00\n\r]~', $name) === 1) {
            throw new InvalidArgumentException('Refusing archive member name '.json_encode($name, JSON_UNESCAPED_SLASHES));
        }

        return $name;
    }

    private static function formatOf(string $path): bool
    {
        $filename = strtolower(basename($path));
        if (str_ends_with($filename, '.zip')) {
            return true;
        }
        if (str_ends_with($filename, '.tar.gz') || str_ends_with($filename, '.tgz')) {
            return false;
        }

        throw new InvalidArgumentException('Unsupported archive format, expected .zip or .tar.gz');
    }
}
