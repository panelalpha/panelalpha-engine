<?php

namespace App\Rules;

use App\Lib\Upload\Uploads;
use Closure;
use Illuminate\Http\UploadedFile;

/**
 * An uploaded file named as an archive the deploy imports: the name decides
 * the format, since the upload is not unpacked until a deploy takes it.
 */
final class ArchiveFileName implements ProblemRule
{
    use RaisesProblem;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value instanceof UploadedFile && Uploads::isArchiveName($value->getClientOriginalName())) {
            return;
        }
        // A .zip name that is too long gets the length message: the format one would point at the wrong fault.
        $bytes = $value instanceof UploadedFile ? Uploads::nameBytes($value->getClientOriginalName()) : 0;
        if ($bytes > Uploads::MAX_NAME_BYTES) {
            $this->reject([
                'field' => $attribute,
                'code' => 'file_name_too_long',
                'message' => "The file name is {$bytes} bytes long; an archive's name may be at most ".Uploads::MAX_NAME_BYTES.' bytes. Rename the file, then upload it.',
                'expected' => 'a file name of 1 to '.Uploads::MAX_NAME_BYTES.' bytes',
                'max_bytes' => Uploads::MAX_NAME_BYTES,
            ], $fail);

            return;
        }

        $this->reject([
            'field' => $attribute,
            'code' => 'file_not_an_archive',
            'message' => 'Upload a .zip, .tar.gz or .tgz archive; the file name says which format it is.',
            'expected' => 'a file named *.zip, *.tar.gz or *.tgz',
        ], $fail);
    }
}
