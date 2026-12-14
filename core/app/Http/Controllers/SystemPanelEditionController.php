<?php

namespace App\Http\Controllers;

use App\Auth\RequestToken;
use App\Auth\SystemProjects;
use App\Auth\TokenAbilities;
use App\Http\Responses\Refusal;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\System;
use App\System\PanelEditionImage;
use App\System\PanelEditionSwitch;
use App\System\PanelSelfProject;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * The engine-hosted panel's edition: its system project switched to another published single-server edition image
 * of the tag it runs. The one operation that may replace the panel's image with a token; every other way stays
 * refused for a system project (EnsureProjectNotProtected).
 */
class SystemPanelEditionController extends Controller
{
    public const FORBIDDEN = 'panel_edition_forbidden';

    public const NO_PANEL = 'panel_not_found';

    public const IMAGE_UNKNOWN = 'panel_image_unknown';

    public const UNSUPPORTED = 'edition_change_unsupported';

    public const SAME_EDITION = 'already_on_edition';

    public const ENGINE_UPDATING = 'engine_update_running';

    public const SWITCHING = 'panel_edition_switch_running';

    /** Held while one request checks that nothing runs and queues its switch. */
    private const LOCK = 'panel-edition-switch';

    private const LOCK_SECONDS = 30;

    #[OA\Get(
        path: '/system/panel-edition',
        summary: 'Read how the latest panel edition switch went',
        description: 'The latest switch of the engine-hosted panel (PUT /system/panel-edition): queued, running, '
            .'succeeded, failed or rolled back, with the image it moved to and the one it replaced. Read from the run '
            .'record on the host, so it answers after the panel container was replaced. `idle` when there has never '
            .'been one. Only the panel\'s own token or a token with full access may read it.',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        x: ['mcp-description' => 'Reads how the latest switch of the engine-hosted panel to another edition went: status queued, running, succeeded, failed or rolled_back (idle when there was none), the image it moved to, the previous image and the reason it failed. Changes nothing.'],
        responses: [
            new OA\Response(response: 200, description: 'The latest switch', content: new OA\JsonContent(ref: '#/components/schemas/PanelEditionSwitch')),
            new OA\Response(response: 403, description: 'Neither the panel\'s own token nor a token with full access', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function show(Request $request): JsonResponse
    {
        return $this->callerRefusal($request) ?? new JsonResponse(app(PanelEditionSwitch::class)->status());
    }

    #[OA\Put(
        path: '/system/panel-edition',
        summary: 'Switch the engine-hosted panel to another edition',
        description: 'Replaces the image of the engine-hosted PanelAlpha panel (this engine\'s system project that runs '
            .'a published panel image) with `ghcr.io/panelalpha/<edition>` of the tag it runs now. Never another '
            .'image: only the single-server editions are taken. It runs on the host in the background and answers 202 '
            .'at once; read how it went from GET /system/panel-edition. The panel\'s data is saved first (the last 3 '
            .'snapshots are kept under /opt/panelalpha/backups/panel-edition), the installer deploys the edition with '
            .'its Admin Area on port 8443 for a paid one, and a panel that does not come up answering HTTP 200 is put '
            .'back on the previous image with the saved data (`rolled_back`). The panel is offline for a few seconds '
            .'while its data is saved and while the new image takes over. A paid edition needs a licence; without one '
            .'it shows its licence screen. Only the panel\'s own token or a token with full access may call it.',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        x: ['mcp-description' => 'Switches the engine-hosted PanelAlpha panel to another single-server edition image (single-server-community, single-server-pro or single-server-business) of the tag it runs, keeping its data; a panel that does not come up is rolled back. Runs in the background: read panel_edition_status. The panel is offline for a few seconds, so ask the operator first.'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['edition'],
            properties: [
                new OA\Property(property: 'edition', type: 'string', enum: PanelEditionImage::SWITCHABLE, example: 'single-server-pro'),
            ],
        )),
        responses: [
            new OA\Response(response: 202, description: 'The switch is queued', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'status', type: 'string', example: 'queued'),
                    new OA\Property(property: 'edition', type: 'string', example: 'single-server-pro'),
                    new OA\Property(property: 'image', type: 'string', example: 'ghcr.io/panelalpha/single-server-pro:v2.1.0'),
                    new OA\Property(property: 'previous_image', type: 'string', example: 'ghcr.io/panelalpha/single-server-community:v2.1.0'),
                    new OA\Property(property: 'run_id', type: 'string', example: '20261214-153012-a1b2c3'),
                ],
            )),
            new OA\Response(response: 403, description: 'Neither the panel\'s own token nor a token with full access', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'No panel to switch (`panel_not_found`), its image is no published edition\'s or has no tag '
                .'(`panel_image_unknown`), it is a Multi Server panel (`edition_change_unsupported`), it already runs that edition '
                .'(`already_on_edition`), or an engine update or another switch is running (`engine_update_running`, '
                .'`panel_edition_switch_running`)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: '`edition` is not one of the single-server editions', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function update(Request $request): JsonResponse
    {
        $refusal = $this->callerRefusal($request);
        if ($refusal !== null) {
            return $refusal;
        }

        /** @var array{edition: string} $params */
        $params = $request->validate([
            'edition' => ['required', 'string', Rule::in(PanelEditionImage::SWITCHABLE)],
        ]);
        $edition = $params['edition'];

        $panel = app(PanelSelfProject::class);
        $project = $panel->find(SystemProjects::forRequest($request)->own());
        if ($project === null) {
            return $this->conflict(self::NO_PANEL, 'This engine runs no PanelAlpha panel as its system project, or more than '
                .'one, so there is no panel to switch. Deploy the edition with the installer instead: installer.sh --edition '
                .$edition.' --allow-edition-change.', null);
        }

        $image = $panel->image($project) ?? '';
        $current = PanelEditionImage::edition($image);
        $tag = PanelEditionImage::tag($image);
        if ($current === null || $tag === null) {
            return $this->conflict(self::IMAGE_UNKNOWN, "The panel '{$project}' runs '{$image}', which is no published "
                .'PanelAlpha edition image with a tag, so there is no tag to switch to. Deploy the edition with the installer instead.', $project);
        }
        if ($current === PanelEditionImage::MULTI_SERVER) {
            return $this->conflict(self::UNSUPPORTED, "The panel '{$project}' is a Multi Server panel; only a single-server "
                .'panel switches between the single-server editions.', $project);
        }
        if ($current === $edition) {
            return $this->conflict(self::SAME_EDITION, "The panel '{$project}' already runs {$edition} ({$image}).", $project);
        }

        $answer = Cache::lock(self::LOCK, self::LOCK_SECONDS)->block(self::LOCK_SECONDS, function () use ($project, $edition, $tag, $image): JsonResponse {
            if (app(System::class)->isUpdateScriptRunning()) {
                return $this->conflict(self::ENGINE_UPDATING, 'An engine update is running; switch the panel once it has finished.', null);
            }
            $switch = app(PanelEditionSwitch::class);
            if ($switch->isRunning()) {
                return $this->conflict(self::SWITCHING, 'Another switch of the panel\'s edition is running; '
                    .'try again once it has finished.', null);
            }

            return new JsonResponse($switch->start($project, $edition, $tag, $image), 202);
        });

        return $answer;
    }

    /**
     * Null for the console, the panel's own token, and a token neither limited to some operations nor to some
     * projects; a 403 for any other.
     */
    private function callerRefusal(Request $request): ?JsonResponse
    {
        $token = RequestToken::of($request);
        if ($token === null || $this->isPanelsOwn($token) || TokenAbilities::of($token)->isUnrestricted()) {
            return null;
        }

        return Refusal::json(403, 'token', self::FORBIDDEN, 'Only the panel\'s own token or a token with full access '
            .'may switch the panel\'s edition or read how a switch went.', null);
    }

    private function isPanelsOwn(PersonalAccessToken $token): bool
    {
        $own = SystemProjects::for($token)->own();

        return $own !== null && User::findByUsername($own)?->isSystem() === true;
    }

    private function conflict(string $code, string $message, ?string $username): JsonResponse
    {
        return Refusal::json(409, 'edition', $code, $message, $username);
    }
}
