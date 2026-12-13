<?php

namespace App\Console\Commands\Concerns;

use App\Auth\OperatorTokens;
use App\Rules\TokenName;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * The `--expires` option and the name rule, shared by the two commands that mint tokens.
 *
 * Sanctum's guard always honoured `expires_at`; nothing ever passed one, so
 * every token on every engine is immortal. This is the opt-in.
 */
trait MintsTokens
{
    /**
     * @return CarbonInterface|null|false the moment, null for never, or false
     *                                    when unreadable — a refusal, not "never"
     */
    protected function expiry(): CarbonInterface|null|false
    {
        $given = $this->option('expires');

        if ($given === null || $given === '' || $given === false) {
            return null;
        }

        if (! is_string($given) || preg_match('/^(\d+)\s*([smhdw])$/i', trim($given), $m) !== 1) {
            $this->error(sprintf(
                'Could not read --expires=%s. Give a number and a unit: 30m, 12h, 90d, 2w.',
                is_string($given) ? $given : gettype($given)
            ));

            return false;
        }

        $amount = (int) $m[1];

        if ($amount < 1) {
            $this->error('--expires has to be at least 1.');

            return false;
        }

        $tooLong = OperatorTokens::tooLong($m[1], $m[2]);
        if ($tooLong !== null) {
            $this->error($tooLong);

            return false;
        }

        return Carbon::now()->add(match (strtolower($m[2])) {
            's' => 'seconds',
            'm' => 'minutes',
            'h' => 'hours',
            'w' => 'weeks',
            default => 'days',
        }, $amount);
    }

    /** Why the API would refuse $name for a token, or null: the console stores no name the API refuses. */
    protected function nameRefusal(string $name): ?string
    {
        $validator = Validator::make(['name' => $name], ['name' => TokenName::rules()]);

        return $validator->fails() ? $validator->errors()->first('name') : null;
    }

    /** How long the token lasts, for the line that says it was created. */
    protected function lifetime(?CarbonInterface $expiry): string
    {
        return $expiry === null
            ? 'never expires'
            : 'expires '.$expiry->format('Y-m-d H:i');
    }
}
