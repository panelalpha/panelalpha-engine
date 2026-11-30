<?php

namespace Tests\Integration\Http;

use App\Http\Requests\ArchiveModeInput;
use App\Lib\Deploy\Source\ArchiveImportMode;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ArchiveModeInputTest extends TestCase
{
    public function test_an_archive_deploy_replaces_unless_asked_to_overwrite(): void
    {
        $this->assertSame(ArchiveImportMode::Replace, ArchiveModeInput::parse(null, true));
        $this->assertSame(ArchiveImportMode::Replace, ArchiveModeInput::parse('', true));
        $this->assertSame(ArchiveImportMode::Replace, ArchiveModeInput::parse('replace', true));
        $this->assertSame(ArchiveImportMode::Overwrite, ArchiveModeInput::parse('overwrite', true));
    }

    public function test_a_deploy_with_no_archive_has_no_mode(): void
    {
        $this->assertNull(ArchiveModeInput::parse(null, false));
    }

    /** @return iterable<string, array{mixed, bool, string}> */
    public static function refused(): iterable
    {
        yield 'neither mode' => ['merge', true, 'mode must be replace or overwrite.'];
        yield 'not a string' => [['overwrite'], true, 'mode must be replace or overwrite.'];
        yield 'no archive to import' => ['overwrite', false, 'mode applies only to a deploy that imports an archive: send zip_path with it.'];
    }

    #[DataProvider('refused')]
    public function test_a_mode_that_cannot_apply_is_refused_on_its_field(mixed $raw, bool $importsArchive, string $message): void
    {
        try {
            ArchiveModeInput::parse($raw, $importsArchive);
            $this->fail('expected a refusal');
        } catch (ValidationException $e) {
            $this->assertSame(['mode' => [$message]], $e->errors());
        }
    }

    public function test_a_job_queued_before_the_choice_existed_replaces(): void
    {
        $this->assertSame(ArchiveImportMode::Replace, ArchiveImportMode::orReplace(null));
        $this->assertSame(ArchiveImportMode::Overwrite, ArchiveImportMode::orReplace('overwrite'));
    }
}
