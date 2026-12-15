<?php

namespace App\System\Project\PhpHosting\WordPress\Migration;

use App\Exceptions\ProblemException;
use App\Http\Requests\WordpressMigrationStoreRequest;
use App\Jobs\MigrateWordpress;
use App\Models\WordpressMigration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Records a WordPress migration with its secret encrypted and queues the job
 * that runs it, for POST /wordpress/migrations and wordpress:migrate alike.
 */
final class MigrationStarter
{
    /** Held from the last check of the target to the insert, so two starts for one domain cannot both pass it. */
    private const LOCK = 'wordpress-migration-start';

    private const LOCK_SECONDS = 15;

    /**
     * @param  array<string, mixed>  $validated  the start body, validated
     *
     * @throws ProblemException when the source site could not send the transfer to this engine
     */
    public function start(array $validated, MigrationTarget $target): WordpressMigration
    {
        TransferAddress::assertReachable();
        $access = SourceAccess::fromValidated($validated);
        $migration = Cache::lock(self::LOCK, self::LOCK_SECONDS)->block(self::LOCK_SECONDS, function () use ($access, $target): WordpressMigration {
            self::assertNoUnfinishedImportTo($target);

            return WordpressMigration::start(
                sourceUrl: $access->url,
                username: $access->username,
                password: $access->password,
                loginUrl: $access->loginUrl,
                sourceIp: $access->sourceIp,
                target: $target,
            );
        });
        MigrateWordpress::dispatch($migration->id);

        return $migration;
    }

    /**
     * The target was checked when the request was read; a parallel start for the same domain may have been stored
     * since. Checked again under the lock, so only one of them is.
     *
     * @throws ProblemException 422 domain_taken
     */
    private static function assertNoUnfinishedImportTo(MigrationTarget $target): void
    {
        if ($target->domain === null) {
            return;
        }

        $running = WordpressMigration::query()
            ->where('target_label', $target->domain)
            ->whereIn('status', WordpressMigration::UNFINISHED_STATUSES)
            ->exists();
        if ($running) {
            throw ProblemException::one(
                'domain',
                'domain_taken',
                "An import into '{$target->domain}' is already running on this engine. Send another `domain`, "
                    .'or wait for that import to finish.',
                ['domain' => $target->domain],
            );
        }
    }

    /**
     * The wordpress:migrate options, validated as the API body is.
     *
     * @param  array<string, string>  $input
     *
     * @throws ProblemException when the target is refused
     * @throws ValidationException when the input is not valid
     */
    public function startFromInput(array $input): WordpressMigration
    {
        $input = WordpressMigrationStoreRequest::withAsciiHosts($input);
        $validated = Validator::make($input, WordpressMigrationStoreRequest::rulesFor($input))->validate();
        $target = (new MigrationTargetResolver)->resolveChoice(
            (string) $validated['url'],
            TargetChoice::fromValidated($validated),
        );

        return $this->start($validated, $target);
    }
}
