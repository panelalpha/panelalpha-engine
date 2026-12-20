<?php

namespace Tests\Unit\System\Project;

use App\System\Project\Dind\VolumeArchive;
use PHPUnit\Framework\TestCase;

/** The restore-beside script for named volumes, byte for byte. */
class VolumeArchiveRestoreScriptTextTest extends TestCase
{
    private const RESTORE = <<<'SH'
set -e
cd /data
work="$1"
mkdir -- "$work"
mkdir -- "$work/incoming"
tar -xzf /archive -C "$work/incoming"
mkdir -- "$work/aside"
for entry in * .*; do
  case "$entry" in
    .|..|"$work") continue ;;
  esac
  [ -e "$entry" ] || [ -L "$entry" ] || continue
  mv -- "$entry" "$work/aside/"
done
: > "$work/swapping"
for entry in "$work"/incoming/* "$work"/incoming/.*; do
  case "${entry##*/}" in
    .|..) continue ;;
  esac
  [ -e "$entry" ] || [ -L "$entry" ] || continue
  mv -- "$entry" ./
done
rm -rf -- "$work/incoming"
SH;

    public function test_the_restore_script_is_unchanged(): void
    {
        $this->assertSame(self::RESTORE, VolumeArchive::volumeRestoreScript());
    }

    public function test_the_restore_script_carries_no_carriage_return(): void
    {
        $this->assertStringNotContainsString("\r", VolumeArchive::volumeRestoreScript());
    }
}
