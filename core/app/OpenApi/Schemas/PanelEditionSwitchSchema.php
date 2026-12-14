<?php

namespace App\OpenApi\Schemas;

use App\System\PanelEditionImage;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PanelEditionSwitch',
    description: 'The latest switch of the engine-hosted panel to another edition image, read back from its run record '
        .'on the host, so it is there after the panel container was replaced.',
    properties: [
        new OA\Property(
            property: 'status',
            type: 'string',
            enum: ['idle', 'queued', 'running', 'succeeded', 'failed', 'rolled_back'],
            example: 'succeeded',
            description: '`idle` when there has never been a switch. `rolled_back`: the new image did not come up, and the '
                .'panel runs the previous image on the data from before the switch. `failed`: it stopped before '
                .'changing anything, or the rollback failed too; `reason` says which.',
        ),
        new OA\Property(property: 'edition', type: 'string', nullable: true, enum: PanelEditionImage::SWITCHABLE, example: 'single-server-pro'),
        new OA\Property(property: 'image', type: 'string', nullable: true, example: 'ghcr.io/panelalpha/single-server-pro:v2.1.0'),
        new OA\Property(property: 'previous_image', type: 'string', nullable: true, example: 'ghcr.io/panelalpha/single-server-community:v2.1.0'),
        new OA\Property(property: 'run_id', type: 'string', nullable: true, example: '20261214-153012-a1b2c3'),
        new OA\Property(property: 'started_at', type: 'integer', nullable: true, example: 1797262212, description: 'Null while it is queued'),
        new OA\Property(property: 'finished_at', type: 'integer', nullable: true, example: 1797262390, description: 'Null until it ends'),
        new OA\Property(property: 'reason', type: 'string', nullable: true, example: null, description: 'Why it failed or was rolled back'),
    ],
)]
class PanelEditionSwitchSchema {}
