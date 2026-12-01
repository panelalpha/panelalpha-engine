<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ProjectSourceSet',
    description: 'The source PUT /projects/{username}/source sets: the git, archive, project, template and backup types of '
        .'ProjectSource. `type` decides which other keys apply; a key of another type is refused (`unknown_field`). git: '
        .'`url`, `branch`, `auth`. archive: exactly one of `upload_id`, `url` or `path`. project: `from`, '
        .'`copy_databases`. template: `container`, `name`, and `wordpress` for a WordPress template. backup: `container`, '
        .'`project`, `backup`.',
    required: ['type'],
    properties: [
        new OA\Property(property: 'type', type: 'string', enum: ['git', 'archive', 'project', 'template', 'backup'], example: 'git',
            description: 'git: clone a repository. archive: deploy a .zip/.tar.gz, replacing ~/project. project: fill an '
                .'empty project with a copy of another on this engine. template: fill an empty project from a template '
                .'in a backup store, of the same kind. backup: fill an empty project from a project\'s backup in a '
                .'backup store, of the same kind, whichever engine wrote it.'),
        new OA\Property(property: 'url', type: 'string', example: 'https://github.com/acme/shop',
            description: 'git: the repository. HTTPS (github.com/owner/repo is completed to https://), or an SSH remote '
                .'(git@host:owner/repo.git, ssh://git@host:port/owner/repo.git), which needs auth type deploy_key. '
                .'archive: an http(s) URL of a .zip or .tar.gz the deploy downloads (format read from the file itself).'),
        new OA\Property(property: 'branch', type: 'string', example: 'main', description: 'git: branch or tag; omitted, the remote\'s default branch. Checked against the remote before anything is stored.'),
        new OA\Property(
            property: 'auth',
            description: 'git: how the clone authenticates; omitted, anonymously. token: an HTTPS token (or a vault:<key> of '
                .'type git_token). deploy_key: an SSH key from POST /vault/deploy-keys, as vault:<key>; its public half must '
                .'be on the repository first.',
            properties: [
                new OA\Property(property: 'type', type: 'string', enum: ['none', 'token', 'deploy_key'], example: 'token'),
                new OA\Property(property: 'token', type: 'string', example: 'vault:Kq3xT9bLmW2vR8nYp4sZ6cHd', description: 'type token: the token, or a vault:<key> of type git_token. Never stored in a task or log.'),
                new OA\Property(property: 'key', type: 'string', example: 'vault:Pd7mW3qZ9xL2vB8nR4tY6cHk', description: 'type deploy_key: the vault:<key> POST /vault/deploy-keys returned.'),
            ],
            type: 'object',
        ),
        new OA\Property(property: 'upload_id', type: 'string', example: 'upl_01jaxk3m5v9w2c8e4r7t6y1b0n', description: 'archive: an id from POST /uploads.'),
        new OA\Property(property: 'path', type: 'string', example: '/project/app.zip', description: 'archive: an archive already in the project home.'),
        new OA\Property(property: 'from', type: 'string', example: 'wp-template', description: 'project: the project to copy, of the same kind (PHP hosting or container). It may be suspended, and is left as it is.'),
        new OA\Property(property: 'copy_databases', type: 'boolean', example: true, description: 'project: copy its databases into new ones owned by the project, under its prefix. Default true; a WordPress needs them.'),
        new OA\Property(property: 'container', type: 'string', example: '1', description: 'template, backup: the id or name of the backup container it is in.'),
        new OA\Property(property: 'name', type: 'string', example: 'wp-shop', description: 'template: the template\'s name in that store.'),
        new OA\Property(property: 'project', type: 'string', example: 'shop', description: 'backup: the name the project had on the engine that wrote the backup.'),
        new OA\Property(property: 'backup', type: 'string', example: '12', description: 'backup: the backup\'s id on that engine (GET /backup-containers/{container}/stored-backups).'),
        new OA\Property(
            property: 'wordpress',
            description: 'template: the administrator of a WordPress template, as on POST /projects; all three required for one.',
            properties: [
                new OA\Property(property: 'admin_user', type: 'string', example: 'admin'),
                new OA\Property(property: 'admin_email', type: 'string', format: 'email', example: 'owner@example.com'),
                new OA\Property(property: 'admin_password', type: 'string', example: 'a long passphrase'),
            ],
            type: 'object',
        ),
    ],
    type: 'object',
)]
class ProjectSourceSetSchema {}
