<?php

namespace App\Lib\DeployHook;

use App\Jobs\RunHookDelivery;
use App\Models\DeployHook;
use App\Models\HookDelivery;
use App\Support\RateLimitWindow;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Decides, while the host waits, what a request to a hook means; deploys are only queued (202). Checks go by trust:
 * provider 400 and secret 401 (both counted by the throttle, 429 once it is full) before the body is read, then
 * replays, then the branch. A delivery that proves its signature is never throttled.
 */
class HookReceiver
{
    /** Unverified requests (no recognised provider, or a bad signature) a single hook tolerates in a minute before 429. */
    private const int MAX_UNVERIFIED_REQUESTS_PER_MINUTE = 30;

    private const int THROTTLE_WINDOW_SECONDS = 60;

    /** How long a hook remembers a signed push body it received; a replay of an older one is acted on again. */
    private const int DIGEST_RETENTION_DAYS = 90;

    /** @var list<HookProvider> */
    private array $providers;

    /**
     * @param  list<HookProvider>|null  $providers
     */
    public function __construct(?array $providers = null)
    {
        $this->providers = $providers ?? [
            new GithubProvider,
            new GitlabProvider,
            new BitbucketCloudProvider,
            new BitbucketDataCenterProvider,
        ];
    }

    public function receive(DeployHook $hook, Request $request): HookResponse
    {
        // Checked first but applied only to a request that fails: a stranger who knows the URL must not be able
        // to lock the owner's signed pushes out by sending junk.
        $throttled = $this->tooManyUnverified($hook);

        $provider = $this->recognise($request);
        if ($provider === null) {
            return $throttled
                ? $this->throttled()
                : $this->rejectUnproven($hook, 'unknown', 'unsupported provider', 400, 'Unsupported provider.');
        }

        $secret = $hook->secret();
        if ($secret === null || ! $this->proves($hook, $provider, $request, $secret)) {
            return $throttled
                ? $this->throttled()
                : $this->rejectUnproven($hook, $provider->name(), 'missing or invalid signature', 401, 'Invalid signature.');
        }

        try {
            $event = $provider->parse($request);
        } catch (InvalidPayload) {
            $this->record($hook, $provider->name(), null, HookDelivery::OUTCOME_REJECTED, 'invalid payload');

            return new HookResponse(400, ['message' => 'Invalid payload.']);
        }

        if ($event->deliveryId !== null && $this->alreadyRecorded($hook, $event->deliveryId)) {
            return $this->duplicate($event);
        }

        return $this->accept($hook, $provider, $request, $event);
    }

    /**
     * Once a signed delivery has reached a hook, only signed ones are accepted, so a static
     * token captured from one of them cannot be sent on its own with any body.
     */
    private function proves(DeployHook $hook, HookProvider $provider, Request $request, string $secret): bool
    {
        if (! $provider->verify($request, $secret)) {
            return false;
        }
        if (! $provider->signsTheBody($request, $secret)) {
            return ! $hook->expectsSignatures();
        }

        $hook->rememberSignedDelivery();

        return true;
    }

    /**
     * A throttled request is not recorded: it is the flood itself, and a row per
     * request would let it fill the table it is burning CPU against.
     */
    private function throttled(): HookResponse
    {
        return new HookResponse(429, ['message' => 'Too many failed signatures for this hook.']);
    }

    private function tooManyUnverified(DeployHook $hook): bool
    {
        RateLimitWindow::forgetIfFromAnotherClock(RateLimiter::getFacadeRoot(), $this->throttleKey($hook), self::THROTTLE_WINDOW_SECONDS);

        return RateLimiter::tooManyAttempts($this->throttleKey($hook), self::MAX_UNVERIFIED_REQUESTS_PER_MINUTE);
    }

    /**
     * Records a request that did not prove its sender and counts it against the hook's throttle.
     * An unrecognised provider costs the sender nothing to fake, so it counts like a bad signature.
     */
    private function rejectUnproven(DeployHook $hook, string $provider, string $reason, int $status, string $message): HookResponse
    {
        RateLimiter::hit($this->throttleKey($hook), self::THROTTLE_WINDOW_SECONDS);
        $this->record($hook, $provider, null, HookDelivery::OUTCOME_REJECTED, $reason);

        return new HookResponse($status, ['message' => $message]);
    }

    private function accept(DeployHook $hook, HookProvider $provider, Request $request, HookEvent $event): HookResponse
    {
        [$outcome, $reason, $change] = $this->decide($hook, $event);

        if ($outcome === HookDelivery::OUTCOME_QUEUED && $this->deployAlreadyRunning($hook)) {
            $outcome = HookDelivery::OUTCOME_COALESCED;
            $reason = 'a deploy is already running for this project';
        }

        $delivery = $this->recordOnce($hook, $provider, $request, $event, $outcome, $reason, $change);
        if ($delivery === null) {
            return $this->duplicate($event);
        }

        if ($outcome === HookDelivery::OUTCOME_QUEUED) {
            $this->supersedeQueuedBefore($hook, $delivery);
        }
        $this->startWork($hook, $delivery, $outcome);

        $body = ['outcome' => $outcome];
        if ($reason !== null) {
            $body['reason'] = $reason;
        }

        return new HookResponse($this->statusFor($event), $body);
    }

    /**
     * This hook's deliveries still on the queue, whose job has not started a deploy yet, are superseded by $delivery:
     * every one force-pulls the branch's head, so only the last of a burst needs to deploy. One whose deploy has started
     * holds the account's lock, and $delivery was coalesced behind it instead.
     */
    private function supersedeQueuedBefore(DeployHook $hook, HookDelivery $delivery): void
    {
        HookDelivery::query()
            ->where('deploy_hook_id', $hook->id)
            ->where('id', '<', $delivery->id)
            ->where('outcome', HookDelivery::OUTCOME_QUEUED)
            ->whereNull('result')
            ->whereNull('deploy_id')
            ->update(['result' => HookDelivery::RESULT_SUPERSEDED]);
    }

    /**
     * A push for the tracked branch waits for a deploy already running on the project (from any
     * source) rather than racing it; Coalescing picks it up once that deploy finishes.
     */
    private function deployAlreadyRunning(DeployHook $hook): bool
    {
        return $hook->user !== null && Coalescing::isRunning($hook->user);
    }

    /**
     * Records the delivery, or returns null when it was already recorded, a concurrent duplicate too. The id is
     * unsigned, so a signed push body is acted on once too, in the row's transaction so a failed write does not burn it.
     */
    private function recordOnce(
        DeployHook $hook,
        HookProvider $provider,
        Request $request,
        HookEvent $event,
        string $outcome,
        ?string $reason,
        ?RefChange $change,
    ): ?HookDelivery {
        $guardBody = $this->guardsTheBody($hook, $provider, $request, $event);
        try {
            return DB::transaction(fn () => ! $guardBody || $this->firstSeen($hook, $request)
                ? $this->record($hook, $provider->name(), $event, $outcome, $reason, $change)
                : null);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * Every signed push is remembered, ignored ones too: whether a push deploys
     * depends on the branch tracked when it arrives, which can change before a replay.
     */
    private function guardsTheBody(DeployHook $hook, HookProvider $provider, Request $request, HookEvent $event): bool
    {
        return $event->kind === HookEvent::PUSH && $provider->signsTheBody($request, (string) $hook->secret());
    }

    private function startWork(DeployHook $hook, HookDelivery $delivery, string $outcome): void
    {
        if ($outcome === HookDelivery::OUTCOME_QUEUED) {
            RunHookDelivery::dispatch($delivery->id);
        } elseif ($outcome === HookDelivery::OUTCOME_COALESCED && $hook->user !== null) {
            Coalescing::defer($delivery, $hook->user);
        }
    }

    private function duplicate(HookEvent $event): HookResponse
    {
        return new HookResponse($this->statusFor($event), ['outcome' => 'duplicate']);
    }

    private function statusFor(HookEvent $event): int
    {
        return $event->kind === HookEvent::PING ? 200 : 202;
    }

    private function recognise(Request $request): ?HookProvider
    {
        foreach ($this->providers as $provider) {
            if ($provider->recognises($request)) {
                return $provider;
            }
        }

        return null;
    }

    /** Scoped to one hook, so an attack on one project never throttles another. */
    private function throttleKey(DeployHook $hook): string
    {
        return 'deploy-hook-unverified:'.$hook->id;
    }

    private function alreadyRecorded(DeployHook $hook, string $deliveryId): bool
    {
        return HookDelivery::query()
            ->where('deploy_hook_id', $hook->id)
            ->where('delivery_id', $deliveryId)
            ->exists();
    }

    private function firstSeen(DeployHook $hook, Request $request): bool
    {
        $this->forgetOldDigests($hook);

        return DB::table('hook_payload_digests')->insertOrIgnore([
            'deploy_hook_id' => $hook->id,
            'digest' => hash('sha256', $request->getContent()),
            'created_at' => now(),
        ]) === 1;
    }

    private function forgetOldDigests(DeployHook $hook): void
    {
        DB::table('hook_payload_digests')
            ->where('deploy_hook_id', $hook->id)
            ->where('created_at', '<', now()->subDays(self::DIGEST_RETENTION_DAYS))
            ->delete();
    }

    /**
     * A push to a suspended project is recorded and not deployed, since the deploy would start its app again.
     *
     * @return array{0: string, 1: ?string, 2: ?RefChange} outcome, why when
     *                                                     ignored, and the change it rests on: the one that deploys or, for
     *                                                     an ignored push, the first, so the row still names a ref
     */
    private function decide(DeployHook $hook, HookEvent $event): array
    {
        if ($event->kind === HookEvent::PING) {
            return [HookDelivery::OUTCOME_IGNORED, 'ping', null];
        }

        if ($event->kind !== HookEvent::PUSH) {
            return [HookDelivery::OUTCOME_IGNORED, 'unsupported event: '.$event->event, null];
        }

        if ($event->changes === []) {
            return [HookDelivery::OUTCOME_IGNORED, 'the push changed no refs', null];
        }

        if ($hook->user?->status === 'suspended') {
            return [HookDelivery::OUTCOME_IGNORED, 'the project is suspended', $event->changes[0]];
        }

        return $this->decidePush($event, $this->trackedBranch($hook));
    }

    /**
     * @return array{0: string, 1: ?string, 2: ?RefChange}
     */
    private function decidePush(HookEvent $event, ?string $tracked): array
    {
        $reasons = [];
        foreach ($event->changes as $change) {
            $why = $this->whyNotDeployed($change, $tracked);
            if ($why === null) {
                return [HookDelivery::OUTCOME_QUEUED, null, $change];
            }

            $reasons[] = $why;
        }

        $reason = count($reasons) === 1
            ? $reasons[0]
            : 'none of '.count($reasons).' changes deploys: '.implode('; ', $reasons);

        return [HookDelivery::OUTCOME_IGNORED, $reason, $event->changes[0]];
    }

    /**
     * Why one ref change is no reason to deploy, or null when it is.
     */
    private function whyNotDeployed(RefChange $change, ?string $tracked): ?string
    {
        if ($change->tag) {
            return 'tag push';
        }

        if ($change->branch === null) {
            return 'not a branch push: '.$change->ref;
        }

        if ($change->deleted) {
            return 'branch deleted: '.$change->branch;
        }

        if ($tracked === null) {
            return 'the checkout is no longer connected to a branch';
        }

        if ($change->branch !== $tracked) {
            return "branch {$change->branch} is not the tracked branch {$tracked}";
        }

        return null;
    }

    /**
     * Read at delivery time, not stored on the hook: the branch belongs to the
     * checkout, so a change of branch is followed rather than copied.
     */
    private function trackedBranch(DeployHook $hook): ?string
    {
        $user = $hook->user;
        if ($user === null) {
            return null;
        }

        $branch = $user->getSiteGit($hook->path_key)['branch'] ?? '';

        return $branch !== '' ? $branch : null;
    }

    /**
     * `event` and `delivery_id` are only written for a delivery that proved who sent it. Older
     * deliveries are pruned here, where a row was just added, so the history stays a bounded window.
     */
    private function record(DeployHook $hook, string $provider, ?HookEvent $event, string $outcome, ?string $reason, ?RefChange $change = null): HookDelivery
    {
        /** @var HookDelivery */
        $delivery = HookDelivery::create([
            'deploy_hook_id' => $hook->id,
            'provider' => $provider,
            'delivery_id' => $event?->deliveryId,
            'event' => $event !== null ? substr($event->event, 0, 64) : null,
            'branch' => $change?->branch !== null ? substr($change->branch, 0, 255) : null,
            'commit' => $change?->commit,
            'outcome' => $outcome,
            'reason' => $reason !== null ? substr($reason, 0, 255) : null,
        ]);

        HookDelivery::pruneOldest($hook->id);

        return $delivery;
    }
}
