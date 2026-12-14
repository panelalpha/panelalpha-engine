<?php

namespace App\Integrations\Storage;

use Aws\Exception\AwsException;
use League\Flysystem\UnableToWriteFile;

/** Why a store refused, on one line: the SDK's own message wraps the reason in the request, the response and its XML. */
final class StorageFailure
{
    /** What an S3 error document says, as the SDK writes it into a message: `<Code> (client): <Message>`. */
    private const SERVICE_ERROR = '/\((?:client|server)\): ([^\n]+)/';

    private const CURL_ERROR = '/cURL error \d+:[^(\n]*/';

    public static function reason(\Throwable $failure): string
    {
        $chain = [$failure];
        $innermost = $failure;
        while ($innermost->getPrevious() !== null) {
            $innermost = $innermost->getPrevious();
            $chain[] = $innermost;
        }

        foreach ($chain as $e) {
            if ($e instanceof AwsException && trim((string) $e->getAwsErrorMessage()) !== '') {
                return self::sentence((string) $e->getAwsErrorMessage());
            }
        }
        foreach ($chain as $e) {
            if (preg_match(self::CURL_ERROR, $e->getMessage(), $match) === 1
                || preg_match(self::SERVICE_ERROR, $e->getMessage(), $match) === 1) {
                return self::sentence($match[1] ?? $match[0]);
            }
        }

        $message = $innermost instanceof UnableToWriteFile && $innermost->reason() !== ''
            ? $innermost->reason()
            : (strtok($innermost->getMessage(), "\n") ?: '');

        return trim($message) === '' ? class_basename($innermost).'.' : self::sentence(mb_strimwidth(trim($message), 0, 300, '…'));
    }

    private static function sentence(string $text): string
    {
        return rtrim(trim($text), '.').'.';
    }
}
