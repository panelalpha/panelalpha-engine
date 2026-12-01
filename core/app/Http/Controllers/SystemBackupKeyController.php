<?php

namespace App\Http\Controllers;

use App\Exceptions\ProblemException;
use App\Http\Requests\BackupKeySetRequest;
use App\Http\Resources\BackupKeyResource;
use App\Lib\Backup\ManifestKey\ManifestKey;
use App\Lib\Backup\ManifestKey\ManifestKeyring;
use App\Lib\Backup\ManifestKey\TooManyManifestKeys;
use OpenApi\Attributes as OA;

/** The key the secret values of every manifest.json are sealed with. Global: a token scoped to some projects is refused. */
class SystemBackupKeyController extends Controller
{
    public function __construct(private readonly ManifestKeyring $keys) {}

    #[OA\Get(
        path: '/system/backup-key',
        summary: 'Show which backup key this engine seals manifests with',
        description: 'Whether a backup key is set, its fingerprint (the first 16 hex characters of the SHA-256 of the '
            .'key\'s 32 bytes), and the fingerprints of the earlier keys kept for reading. With a key set, the secret '
            .'values of every manifest.json this engine writes, a backup\'s or a template\'s, are sealed with it: env '
            .'values, the app login and database password, kept certificate files, the site password hash, and the '
            .'MySQL, FTP and SFTP password hashes. The archives beside the manifest (files, volumes, database dumps, '
            .'the account\'s panelalpha.tar.gz) are not encrypted. A key is never returned. `unreadable` is true when '
            .'keys are stored that this engine can no longer read because its APP_KEY changed: set the key again. '
            .'Refused with 403 for a token scoped to some projects.',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        x: ['mcp-description' => 'Reports whether this engine seals the secret values of backup and template manifests with a backup key: the current key\'s fingerprint and the fingerprints of earlier keys kept for reading. Never returns a key. Refused 403 for a project-scoped token.'],
        responses: [
            new OA\Response(response: 200, description: 'The backup keys held, by fingerprint', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/BackupKey')],
            )),
            new OA\Response(response: 403, description: 'The caller\'s token is scoped to some projects', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function show(): BackupKeyResource
    {
        return new BackupKeyResource($this->keys);
    }

    #[OA\Put(
        path: '/system/backup-key',
        summary: 'Set the backup key manifests are sealed with',
        description: '`encryption_key` is 32 random bytes in standard base64 (44 characters), or a `vault:<key>` '
            .'reference to a vault entry of type `encryption_key` and scope `global` that holds one, so the key need '
            .'not pass through the caller: an entry of another type, one of scope `project`, one with nothing pasted '
            .'or an unknown reference is a 422 on `encryption_key`, and what the entry holds is held to the same '
            .'rule as a key sent directly. It becomes the current '
            .'key unless `current` is false: every manifest.json written from now on has its secret values sealed with it (XChaCha20-Poly1305, '
            .'one nonce per value, each value bound to its field and its manifest). The key it replaces is kept as an '
            .'earlier key, so manifests written with it are still read; setting a key this engine already holds makes '
            .'it current again. Engines that share a backup store need the same key to restore each other\'s backups '
            .'and templates. With `current: false` the key is only added to the earlier keys, for reading the manifests '
            .'another engine or an earlier setup sealed with it: the current key, and so what this engine seals with, '
            .'does not change at any moment. Without a current key it is held the same way, none becomes current and '
            .'manifests stay plain; a key this engine already holds, current or earlier, is left as it is and answered '
            .'200; the limit of '.ManifestKeyring::MAX_KEYS.' keys counts it. An engine takes `current` only when GET /system/info '
            .'lists `backup_key_reading_only` in `features`: one without it ignores the field and makes the key '
            .'current, so check before sending false. The engine stores the key sealed with its APP_KEY and never returns it: keep it in the '
            .'panel. A manifest sealed with a key no engine holds any more cannot be restored. 409 `backup_keys_full` '
            .'when '.ManifestKeyring::MAX_KEYS.' keys are held already. Refused with 403 for a token scoped to some projects.',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        x: ['mcp-description' => 'Sets the backup key that seals the secret values of every backup and template manifest this engine writes from now on. **Never ask for the key in the conversation and never generate one yourself.** Call vault_secret_create with `type: encryption_key` and `scope: global`, give the operator the paste `url` (the page says how to make a key and refuses anything but 32 random bytes in base64), wait until vault_secret_status says it is filled, then pass the returned `vault:<key>` as `encryption_key`. An entry of scope `project` or of another type is refused. A literal base64 key is accepted too, for a panel that holds the key itself. The key it replaces is kept for reading. Pass `current: false` to add a key for reading only, for backups and templates sealed with another key: what this engine seals with does not change, and a key already held stays as it is (only when system_info lists the feature `backup_key_reading_only`; an older engine ignores `current` and makes the key current). Engines sharing a backup store need the same key. The key is never returned, so keep it: a manifest sealed with a key no engine holds cannot be restored. Ask the operator to confirm first. Refused 403 for a project-scoped token.'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: [BackupKeySetRequest::FIELD],
            properties: [
                new OA\Property(property: BackupKeySetRequest::FIELD, type: 'string', format: 'password', maxLength: ManifestKey::ENCODED_LENGTH, description: 'The `vault:<key>` of a global vault entry of type `encryption_key`, or the key itself: 32 random bytes in standard base64, for example the output of `openssl rand -base64 32`.'),
                new OA\Property(property: BackupKeySetRequest::CURRENT, type: 'boolean', default: true, description: 'True, the default, makes the key the current one. False adds it to the earlier keys, for reading only: the current key and what manifests are sealed with stay as they are. Send false only to an engine whose GET /system/info lists the feature `backup_key_reading_only`.'),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'The backup keys held, by fingerprint', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/BackupKey')],
            )),
            new OA\Response(response: 403, description: 'The caller\'s token is scoped to some projects', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: '`backup_keys_full`', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 422, description: 'Not 32 bytes in standard base64, a vault reference that cannot be used for it, or a `current` that is not a boolean', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function update(BackupKeySetRequest $request): BackupKeyResource
    {
        try {
            $request->becomesCurrent() ? $this->keys->set($request->key()) : $this->keys->keep($request->key());
        } catch (TooManyManifestKeys $e) {
            throw ProblemException::conflict(BackupKeySetRequest::FIELD, 'backup_keys_full', $e->getMessage());
        }

        return new BackupKeyResource($this->keys);
    }

    #[OA\Delete(
        path: '/system/backup-key/{fingerprint}',
        summary: 'Remove a backup key from this engine',
        description: 'Removes the key with that fingerprint. Removing an earlier key means this engine no longer reads '
            .'the manifests sealed with it: they answer 409 `backup_key_mismatch` on restore until the key is set again. '
            .'Removing the current key leaves no current key, so manifests are written with their secret values in '
            .'plain again; no earlier key takes its place. This cannot be undone here: the key is not kept. 404 '
            .'`backup_key_not_found` for a fingerprint this engine does not hold. Refused with 403 for a token scoped '
            .'to some projects.',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        x: ['mcp-description' => 'Removes a backup key from this engine by fingerprint. Manifests sealed with it can no longer be restored here until the key is set again; removing the current key makes new manifests plain again. The key is not kept, so this cannot be undone here. Ask the operator to confirm first. Refused 403 for a project-scoped token.'],
        parameters: [
            new OA\Parameter(name: 'fingerprint', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9a-f]{16}$'), description: 'The key\'s fingerprint, as GET /system/backup-key lists it.'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The backup keys still held, by fingerprint', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/BackupKey')],
            )),
            new OA\Response(response: 403, description: 'The caller\'s token is scoped to some projects', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: '`backup_key_not_found`', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function destroy(string $fingerprint): BackupKeyResource
    {
        if (! ManifestKey::isFingerprint($fingerprint) || ! $this->keys->forget($fingerprint)) {
            throw self::notFound();
        }

        return new BackupKeyResource($this->keys);
    }

    private static function notFound(): ProblemException
    {
        $e = ProblemException::one('fingerprint', 'backup_key_not_found', 'This engine holds no backup key with that fingerprint.');
        $e->status = 404;

        return $e;
    }
}
