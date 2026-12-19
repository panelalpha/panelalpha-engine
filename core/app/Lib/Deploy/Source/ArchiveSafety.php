<?php

namespace App\Lib\Deploy\Source;

/**
 * Validate archive contents before extraction into a user home: names, member types, symlink targets
 * and declared size. The caller stages an immutable copy first (Dind::importProjectArchive()).
 */
class ArchiveSafety
{
    /** Public: the deploy failure explainer names it in its advice for the refusal. */
    public const MAX_ENTRIES = 100000;

    /** The longest file or folder name the filesystem stores (NAME_MAX), in bytes. */
    private const MAX_NAME_BYTES = 255;

    private const NAME_TOO_LONG_MESSAGE = 'Archive contains a file or folder name longer than 255 bytes, which cannot be stored; shorten it and create the archive again.';

    /** The longest path, its folders included, the kernel opens (PATH_MAX less its NUL), in bytes. */
    private const MAX_PATH_BYTES = 4095;

    /** Also {@see UploadedArchive}'s refusal of a zip member path zipinfo will not list. */
    public const PATH_TOO_LONG_MESSAGE = 'Archive contains a file whose path, its folders included, is longer than 4095 bytes, which cannot be stored; '
        .'use shorter or fewer nested folder names and create the archive again.';

    private const NAME_UNZIP_RENAMES = '/[\x00-\x1f\x7f\xff]|\^[@-_]|;\d*\z/';

    private const UNZIP_RENAMES_MESSAGE = 'Archive contains a file name unzip would rename on extraction, such as one with a control character, byte 0xff or a trailing ";1".';

    /** An `unzip -Z` member made on MS-DOS: `-rw-a--  2.0 fat  30 b- stor 80-Jan-01 00:00 name`. */
    private const DOS_MEMBER_LINE = '/^\S+\s+\d+\.\d+ fat +\d+ \S+ \S+ \S+ \S+ (.*)$/';

    private const BACKSLASH_MESSAGE = 'Archive uses backslashes in file names, which would be extracted as part of each name rather than as folders; re-create it with forward slashes.';

    /**
     * A member line of `tar -tv` or `unzip -Z` with a Unix mode: `-rw-r--r-- user/group 12 …`, `-rw-r--r--  3.0 unx 12 tx …`.
     * GNU tar lists a hard link as `h`, so it is a member too: the type check refuses it unless
     * {@see assertTarHardLinksStayInside()} vouched for it.
     */
    private const UNIX_MODE_LINE = '/^([bcdhlpsD?-])[rwxsStT-]{9}[.+@]?\s+(.*)$/';

    /** GNU tar's hard link line: `hrw-r--r-- owner/group 0 2024-01-01 00:00 name link to target`. */
    private const TAR_HARD_LINK_LINE = '/^h\S{9}[.+@]?\s+\S+\s+\d+\s+\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}(?::\d{2})?\s(.*)$/';

    private const HARD_LINK_MESSAGE = 'Archive contains a hard link to a file that is not stored before it in the archive, which cannot be hosted.';

    /**
     * An `unzip -Z` member line with the attributes zipinfo prints for MS-DOS and the systems sharing them (ntf, hpf, vft):
     * `-rw-a--  2.0 fat  30 b- stor …`. A file, a folder or a volume label, which unzip skips; never a link or a device.
     */
    private const DOS_ATTRIBUTES_LINE = '/^([-dV])r[-w][-x][-a][-h][-s] +\d+\.\d+ [a-z]{3} +(\d+) [tTbB][-xXlL] /';

    /** Any `unzip -Z` member line, whatever its attributes look like: VMS's `RWED,RWED,RWED`, an Amiga's `?hsparwed`. */
    private const ZIP_MEMBER_LINE = '/^[^\s:]+ +(?:\d+\.\d+ +)?\S+ +\d+ [tTbB][-xXlL] \S+ \S+ \S+ /';

    /** `?` (no type bits) extracts as a regular file and unzip skips a volume label (`V`); links are assertLinksStayInside()'s. */
    private const HOSTED_TYPES = ['-', 'd', '?', 'l', 'V'];

    private const UNREADABLE_MESSAGE = 'Archive lists a member whose type or size cannot be read, as a zip made on VMS or an Amiga does; re-create it on Windows, macOS or Linux.';

    private const TAR_ESCAPES = [
        '\\' => '\\', 'a' => "\x07", 'b' => "\x08", 'f' => "\f", 'n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\v",
    ];

    /** A backstop against a zip bomb, not a quota: the per-account limit is the filesystem's job. */
    public const MAX_UNCOMPRESSED_BYTES = 5 * 1024 * 1024 * 1024;

    public static function assertSafeListing(string $listing): void
    {
        self::assertSafeNames(self::names($listing));
    }

    /**
     * @param  list<string>  $names  as the extractor writes them ({@see unescapeTarNames()} for tar); only zip uses `\`
     */
    public static function assertSafeNames(array $names, bool $backslashSeparates = true): void
    {
        if (count($names) > self::MAX_ENTRIES) {
            throw new \InvalidArgumentException('Archive contains too many entries.');
        }

        foreach ($names as $name) {
            self::assertSafePath($name, $backslashSeparates);
        }
    }

    /**
     * A name that is not UTF-8 (a legacy zip's `caf\xe9.txt`) or holds a control character (a tar's tab or line break)
     * is unpacked into a file the file manager lists and can then never open, rename or delete, as every path holding
     * one is refused there: such an archive is refused before anything is unpacked.
     *
     * @param  list<string>  $names  as the extractor writes them ({@see unescapeTarNames()} for tar)
     */
    public static function assertNamesTheFileManagerOpens(array $names): void
    {
        foreach ($names as $name) {
            if (! mb_check_encoding($name, 'UTF-8')) {
                throw new \InvalidArgumentException(
                    'Archive contains a file name that is not UTF-8 text ('.mb_scrub($name, 'UTF-8').'); '
                    .'the file manager could not open, rename or delete it. Rename it and create the archive again.'
                );
            }
            if (preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
                throw new \InvalidArgumentException(
                    'Archive contains a file name with a control character such as a tab or a line break ('
                    .addcslashes($name, "\0..\37\177").'); the file manager could not open, rename or delete it. '
                    .'Rename it and create the archive again.'
                );
            }
        }
    }

    /**
     * unzip writes a name without its control bytes, 0x7f, 0xff and a trailing `;<digits>` (a VMS
     * version), which `unzip -Z1` all lists. It lists a control byte as `^X`, so a literal `^X` goes too.
     *
     * @param  list<string>  $names  as `unzip -Z1` lists them
     */
    public static function assertUnzipKeepsNames(array $names): void
    {
        foreach ($names as $name) {
            if (preg_match(self::NAME_UNZIP_RENAMES, $name) === 1) {
                throw new \InvalidArgumentException(self::UNZIP_RENAMES_MESSAGE);
            }
        }
    }

    private const DUPLICATE_MESSAGE = 'Archive contains two members with the same name; unzip would write the last one over the first, '
        .'so the checks could not see what is extracted. Create the archive again without the duplicate.';

    /**
     * Two zip members of one name are each listed, but unzip writes the last over the first and `unzip -p` reads both
     * as one: a link's checked target could be the two targets joined while the second alone is written. A directory
     * entry repeated, as fat jars carry them, writes nothing over anything.
     *
     * @param  list<string>  $names  as `unzip -Z1` lists them
     */
    public static function assertZipNamesUnique(array $names): void
    {
        $seen = [];
        foreach ($names as $name) {
            $path = implode('/', self::components($name));
            if (isset($seen[$path]) && ! str_ends_with($name, '/')) {
                throw new \InvalidArgumentException(self::DUPLICATE_MESSAGE);
            }
            $seen[$path] = true;
        }
    }

    /**
     * unzip reads a member name only up to a NUL byte, so `nul\0byte.txt` is listed and written as `nul` and two
     * members can land on one name: the listing {@see assertUnzipKeepsNames()} reads never shows it, and ZipArchive
     * reads the byte as a space. The zip's central directory holds the whole name, as stored and in a Unicode Path
     * field. A directory that cannot be read is left to the listing and {@see ArchiveUnpackedSize}, which refuse it.
     */
    public static function assertZipNamesHaveNoNul(string $path): void
    {
        $file = @fopen($path, 'rb');
        if ($file === false) {
            return;
        }

        try {
            $directory = self::zipCentralDirectory($file);
            if ($directory === null) {
                return;
            }
            [$start, $entries] = $directory;
            if (fseek($file, $start) !== 0) {
                return;
            }
            for ($i = 0; $i < $entries; $i++) {
                $header = (string) fread($file, 46);
                if (strlen($header) < 46 || ! str_starts_with($header, "PK\x01\x02")) {
                    return;
                }
                ['name' => $nameLength, 'extra' => $extraLength, 'comment' => $commentLength] = (array) unpack('vname/vextra/vcomment', $header, 28);
                $name = $nameLength > 0 ? (string) fread($file, $nameLength) : '';
                $extra = $extraLength > 0 ? (string) fread($file, $extraLength) : '';
                if (str_contains($name, "\0") || str_contains(self::unicodePathField($extra), "\0")) {
                    throw new \InvalidArgumentException(self::UNZIP_RENAMES_MESSAGE);
                }
                if ($commentLength > 0 && fseek($file, $commentLength, SEEK_CUR) !== 0) {
                    return;
                }
            }
        } finally {
            fclose($file);
        }
    }

    /**
     * Where the central directory starts and how many entries it holds, counted back from the end-of-central-directory
     * record (Zip64 too), so data prepended to the zip, as a self-extracting one carries, does not move it.
     *
     * @param  resource  $file
     * @return ?array{int, int}
     */
    private static function zipCentralDirectory($file): ?array
    {
        $size = (int) (fstat($file)['size'] ?? 0);
        $tailLength = min($size, 22 + 65535);
        if ($tailLength < 22 || fseek($file, $size - $tailLength) !== 0) {
            return null;
        }
        $tail = (string) fread($file, $tailLength);
        $at = strrpos($tail, "PK\x05\x06");
        if ($at === false || $at + 22 > strlen($tail)) {
            return null;
        }
        ['entries' => $entries, 'size' => $cdSize] = (array) unpack('ventries/Vsize', $tail, $at + 10);
        $end = $size - $tailLength + $at;
        if ($entries !== 0xFFFF && $cdSize !== 0xFFFFFFFF) {
            return $end >= $cdSize ? [$end - $cdSize, (int) $entries] : null;
        }

        // Zip64: the locator just before the record points at the Zip64 record, which holds the real numbers.
        if ($at < 20 || substr($tail, $at - 20, 4) !== "PK\x06\x07") {
            return null;
        }
        // Right before the locator, or where the locator says when the record carries extensible data.
        foreach ([$end - 20 - 56, (int) ((array) unpack('P', $tail, $at - 12))[1]] as $record) {
            if ($record < 0 || fseek($file, $record) !== 0) {
                continue;
            }
            $zip64 = (string) fread($file, 56);
            if (strlen($zip64) === 56 && str_starts_with($zip64, "PK\x06\x06")) {
                ['entries' => $entries, 'size' => $cdSize] = (array) unpack('Pentries/Psize', $zip64, 32);

                return $record >= $cdSize ? [$record - (int) $cdSize, (int) $entries] : null;
            }
        }

        return null;
    }

    /** The name an Info-ZIP Unicode Path extra field (0x7075) gives, which unzip uses in place of the stored one. */
    private static function unicodePathField(string $extra): string
    {
        for ($at = 0; $at + 4 <= strlen($extra);) {
            ['id' => $id, 'length' => $length] = (array) unpack('vid/vlength', $extra, $at);
            if ($id === 0x7075 && $length > 5) {
                return substr($extra, $at + 9, $length - 5);
            }
            $at += 4 + (int) $length;
        }

        return '';
    }

    /**
     * unzip reads `\` as a folder separator only in a name made on MS-DOS that holds no `/`, as Windows tools write
     * them; anywhere else it stays a character of the file name. {@see assertSafeNames()} reads every `\` as a separator.
     *
     * @param  string  $listing  `unzip -Z`
     * @param  list<string>  $names  as `unzip -Z1` lists them
     */
    public static function assertBackslashesSeparateFolders(string $listing, array $names): void
    {
        $madeOnDos = self::membersMadeOnDos($listing);
        foreach (array_count_values($names) as $name => $members) {
            if (self::unzipKeepsBackslashesIn((string) $name, $members, $madeOnDos)) {
                throw new \InvalidArgumentException(self::BACKSLASH_MESSAGE);
            }
        }
    }

    /** @param  array<string, int>  $madeOnDos */
    private static function unzipKeepsBackslashesIn(string $name, int $members, array $madeOnDos): bool
    {
        return str_contains($name, '\\') && (str_contains($name, '/') || ($madeOnDos[$name] ?? 0) !== $members);
    }

    /** @return array<string, int> name => how many members of that name were made on MS-DOS */
    private static function membersMadeOnDos(string $listing): array
    {
        $made = [];
        foreach (preg_split('/\r?\n/', $listing) ?: [] as $line) {
            if (preg_match(self::DOS_MEMBER_LINE, $line, $match) === 1) {
                $made[$match[1]] = ($made[$match[1]] ?? 0) + 1;
            }
        }

        return $made;
    }

    /**
     * GNU tar prints names in its `escape` quoting style (`\\`, C escapes, `\ooo` for non-ASCII bytes);
     * the extractor writes the raw bytes, so the checks must too.
     *
     * @param  list<string>  $names  lines of `tar --quoting-style=escape -t`
     * @return list<string>
     */
    public static function unescapeTarNames(array $names): array
    {
        return array_map(self::unescapeTarName(...), $names);
    }

    private static function unescapeTarName(string $name): string
    {
        return (string) preg_replace_callback(
            '/\\\\([0-3][0-7]{2}|.?)/s',
            static fn (array $escape): string => self::tarEscaped($escape[1]),
            $name
        );
    }

    private static function tarEscaped(string $code): string
    {
        if (strlen($code) === 3) {
            return chr((int) octdec($code));
        }

        return self::TAR_ESCAPES[$code] ?? throw new \InvalidArgumentException('Archive contains an invalid path.');
    }

    private const LINK_MESSAGE = 'Archive contains a symbolic link, which could redirect extraction outside the project directory.';

    /**
     * Reject members that are not regular files, directories or symlinks, from the leading mode or attributes column alone.
     * A tar hard link passes only when $hardLinksChecked: the caller ran {@see assertTarHardLinksStayInside()} on the
     * same listing. Anything else listed as `h`, as a zip listing never is, refuses.
     */
    public static function assertRegularMembersOnly(string $listing, bool $hardLinksChecked = false): void
    {
        foreach (self::lines($listing) as $line) {
            $member = self::member($line);
            if ($member !== null && $member['type'] === 'h' && $hardLinksChecked) {
                continue;
            }
            if ($member !== null && ! in_array($member['type'], self::HOSTED_TYPES, true)) {
                throw new \InvalidArgumentException('Archive contains a special file, which cannot be hosted.');
            }
        }
    }

    /**
     * A member line's type and declared size, null for a line that lists none, such as unzip's header and totals.
     * A zip member listed in neither the Unix nor the MS-DOS form refuses: it would go unchecked.
     *
     * @return array{type: string, size: ?int}|null
     */
    private static function member(string $line): ?array
    {
        if (preg_match(self::UNIX_MODE_LINE, $line, $match) === 1) {
            return ['type' => $match[1], 'size' => self::firstNumericField($match[2])];
        }
        if (preg_match(self::DOS_ATTRIBUTES_LINE, $line, $match) === 1) {
            return ['type' => $match[1], 'size' => (int) $match[2]];
        }
        if (preg_match(self::ZIP_MEMBER_LINE, $line) === 1) {
            throw new \InvalidArgumentException(self::UNREADABLE_MESSAGE);
        }

        return null;
    }

    /** @return list<string> */
    private static function lines(string $listing): array
    {
        $lines = preg_split('/\r?\n/', $listing);
        if ($lines === false) {
            throw new \InvalidArgumentException('Could not inspect archive contents.');
        }

        return $lines;
    }

    /**
     * The symlink members of a `tar -tvzf` listing (`lrwxrwxrwx owner/group size date time name -> target`),
     * unescaped; a link line that cannot be read unambiguously refuses.
     *
     * @param  list<string>  $names  {@see names()} of the same archive, still escaped
     * @return array<string, string>
     */
    public static function tarLinks(string $listing, array $names): array
    {
        $links = [];
        foreach (self::linkLines($listing) as $line) {
            if (preg_match('/^l\S{9}[.+@]?\s+\S+\s+\d+\s+\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}(?::\d{2})?\s(.*)$/', $line, $match) !== 1) {
                throw new \InvalidArgumentException(self::LINK_MESSAGE);
            }
            $found = array_values(array_filter($names, static fn (string $name): bool => str_starts_with($match[1], $name.' -> ')));
            if (count($found) !== 1) {
                throw new \InvalidArgumentException(self::LINK_MESSAGE);
            }
            $links[self::unescapeTarName($found[0])] = self::unescapeTarName(substr($match[1], strlen($found[0]) + 4));
        }

        return $links;
    }

    /**
     * A tar hard link is made by `link()`ing to a member tar has already written, so it is safe only when its target
     * is a file stored before it in the same archive: a target outside the archive (GNU tar strips a leading `../`
     * or `/` and then fails on a name that is not there), a folder or a later member is refused here, before anything
     * is unpacked, rather than surfacing tar's own error. A line that cannot be read unambiguously refuses.
     *
     * @param  string  $listing  `tar --quoting-style=escape -tvzf`
     * @param  list<string>  $names  {@see names()} of the same archive, still escaped, in archive order
     */
    public static function assertTarHardLinksStayInside(string $listing, array $names): void
    {
        foreach (self::lines($listing) as $line) {
            if (! str_starts_with($line, 'h')) {
                continue;
            }
            if (preg_match(self::TAR_HARD_LINK_LINE, $line, $match) !== 1) {
                throw new \InvalidArgumentException(self::HARD_LINK_MESSAGE);
            }
            $found = array_keys(array_filter($names, static fn (string $name): bool => str_starts_with($match[1], $name.' link to ')));
            if (count($found) !== 1) {
                throw new \InvalidArgumentException(self::HARD_LINK_MESSAGE);
            }
            $at = $found[0];
            $target = substr($match[1], strlen($names[$at]) + strlen(' link to '));
            $before = array_slice($names, 0, $at);
            if ($target === '' || str_ends_with($target, '/') || ! in_array($target, $before, true)) {
                throw new \InvalidArgumentException(self::HARD_LINK_MESSAGE);
            }
            self::assertSafePath(self::unescapeTarName($target), backslashSeparates: false);
        }
    }

    /**
     * The symlink members of an `unzip -Z` listing, by name; the caller reads each target from its contents.
     *
     * @param  list<string>  $names  {@see names()} of the same archive
     * @return list<string>
     */
    public static function zipLinkNames(string $listing, array $names): array
    {
        $links = [];
        foreach (self::linkLines($listing) as $line) {
            $found = array_values(array_filter($names, static fn (string $name): bool => str_ends_with($line, ' '.$name)));
            usort($found, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
            if ($found === []) {
                throw new \InvalidArgumentException(self::LINK_MESSAGE);
            }
            $links[] = $found[0];
        }

        return $links;
    }

    /**
     * Members of a names-only listing ({@see assertSafeListing()}).
     *
     * @return list<string>
     */
    public static function names(string $listing): array
    {
        return array_values(array_filter(
            array_map(static fn (string $line): string => rtrim($line, "\r"), preg_split('/\n/', $listing) ?: []),
            static fn (string $line): bool => $line !== ''
        ));
    }

    /**
     * Refuse a symlink that could lead out of the archive: an absolute or empty target, a `..` above the root,
     * a path through another symlink, or any member stored below one. Walking real directories only, lexical is exact.
     *
     * @param  array<string, string>  $links  link member => target
     * @param  list<string>  $names  every member
     */
    public static function assertLinksStayInside(array $links, array $names): void
    {
        if ($links === []) {
            return;
        }
        $linkPaths = self::linkPaths($links);
        self::assertNothingBelowLinks($names, $linkPaths);

        foreach ($links as $link => $target) {
            self::assertTargetStaysInside((string) $link, $target, $linkPaths);
        }
    }

    /**
     * A `\` in a link's name or target is refused: whether it separates decides how far `..` climbs.
     *
     * @param  array<string, string>  $links
     * @return array<string, true>
     */
    private static function linkPaths(array $links): array
    {
        $linkPaths = [];
        foreach ($links as $link => $target) {
            if (str_contains((string) $link, '\\') || str_contains($target, '\\')) {
                throw new \InvalidArgumentException(self::LINK_MESSAGE);
            }
            $linkPaths[implode('/', self::components((string) $link))] = true;
        }

        return $linkPaths;
    }

    /**
     * @param  list<string>  $names
     * @param  array<string, true>  $linkPaths
     */
    private static function assertNothingBelowLinks(array $names, array $linkPaths): void
    {
        foreach ($names as $name) {
            $parents = self::components($name);
            array_pop($parents);
            $path = [];
            foreach ($parents as $part) {
                $path[] = $part;
                if (isset($linkPaths[implode('/', $path)])) {
                    throw new \InvalidArgumentException(self::LINK_MESSAGE);
                }
            }
        }
    }

    /**
     * The last component may be a link itself: it is checked on its own.
     *
     * @param  array<string, true>  $linkPaths
     */
    private static function assertTargetStaysInside(string $link, mixed $target, array $linkPaths): void
    {
        if ($target === '' || str_contains($target, "\0") || str_starts_with($target, '/')) {
            throw new \InvalidArgumentException(self::LINK_MESSAGE);
        }
        $at = self::components($link);
        array_pop($at);
        $parts = self::components($target, keepDotDot: true);
        foreach ($parts as $i => $part) {
            if ($part === '..') {
                if ($at === []) {
                    throw new \InvalidArgumentException(self::LINK_MESSAGE);
                }
                array_pop($at);

                continue;
            }
            $at[] = $part;
            if ($i < count($parts) - 1 && isset($linkPaths[implode('/', $at)])) {
                throw new \InvalidArgumentException(self::LINK_MESSAGE);
            }
        }
    }

    /** @return list<string> */
    private static function linkLines(string $listing): array
    {
        return array_values(array_filter(
            preg_split('/\r?\n/', $listing) ?: [],
            static fn (string $line): bool => preg_match('/^l[rwxsStT-]{9}[.+@]?\s/', $line) === 1
        ));
    }

    /**
     * A path's components without `.` and empty ones; `..` only when asked for ({@see assertSafePath()}).
     *
     * @return list<string>
     */
    private static function components(string $path, bool $keepDotDot = false): array
    {
        return array_values(array_filter(
            explode('/', str_replace('\\', '/', $path)),
            static fn (string $part): bool => $part !== '' && $part !== '.' && ($keepDotDot || $part !== '..')
        ));
    }

    /**
     * Reject an archive that declares more than $maxBytes unpacked, or a member whose size cannot be read. After a Unix
     * mode the size is the first all-digit field. A self-declared number; {@see ArchiveUnpackedSize} counts the real bytes.
     * Given the archive's own size, the declared total is held to the same ratio as the counted one: a sparse tar member
     * declares the size it is written at while its stream holds next to nothing.
     */
    public static function assertUncompressedSizeWithin(
        string $listing,
        int $maxBytes = self::MAX_UNCOMPRESSED_BYTES,
        int $archiveBytes = 0
    ): void {
        $total = 0;
        foreach (self::lines($listing) as $line) {
            $member = self::member($line);
            if ($member === null) {
                continue;
            }

            $total += $member['size'] ?? throw new \InvalidArgumentException(self::UNREADABLE_MESSAGE);
            if ($total > $maxBytes) {
                throw new \InvalidArgumentException(sprintf(
                    'Archive unpacks to more than %d MB, which is more than this server accepts.',
                    intdiv($maxBytes, 1024 * 1024)
                ));
            }
        }

        ArchiveUnpackedSize::assertDeclaredWithinRatio($total, $archiveBytes);
    }

    private static function firstNumericField(string $rest): ?int
    {
        $fields = preg_split('/\s+/', trim($rest)) ?: [];
        foreach ($fields as $field) {
            if ($field !== '' && ctype_digit($field)) {
                return (int) $field;
            }
        }

        return null;
    }

    public static function assertSafePath(string $path, bool $backslashSeparates = true): void
    {
        if (str_contains($path, "\0")) {
            throw new \InvalidArgumentException('Archive contains an invalid path.');
        }

        if ($backslashSeparates) {
            $path = str_replace('\\', '/', $path);
        }
        if (str_starts_with($path, '/') || preg_match('/^[a-zA-Z]:\//', $path) === 1) {
            throw new \InvalidArgumentException('Archive contains an absolute path.');
        }

        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                throw new \InvalidArgumentException('Archive contains a path outside the project directory.');
            }
            if (strlen($part) > self::MAX_NAME_BYTES) {
                throw new \InvalidArgumentException(self::NAME_TOO_LONG_MESSAGE);
            }
        }
        if (strlen($path) > self::MAX_PATH_BYTES) {
            throw new \InvalidArgumentException(self::PATH_TOO_LONG_MESSAGE);
        }
    }
}
