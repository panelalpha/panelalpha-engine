<?php

namespace App\Lib\Project\Image;

use App\Lib\Deploy\Registry\ImageReference;

/**
 * The shape of an `image` source: a valid image reference, a port, volumes as name => absolute path, a command, and
 * a registry login as {"type": "token", "username", "token"}. Whether the registry has the image is asked later.
 */
final class ImageSourceCheck
{
    private const MAX_VOLUMES = 20;

    private const MAX_COMMAND_LENGTH = 4096;

    private const VOLUME_NAME = '/^[a-z0-9][a-z0-9_.-]{0,63}$/';

    private const AUTH_KEYS = ['type', 'username', 'token'];

    /** @var list<array<string, mixed>> */
    private array $problems = [];

    /**
     * @param  array<string, mixed>  $source
     * @return list<array<string, mixed>>
     */
    public static function problems(array $source): array
    {
        $check = new self;
        $check->checkImage($source['image'] ?? null);
        $check->checkPort($source['port'] ?? null);
        $check->checkVolumes($source['volumes'] ?? null);
        $check->checkCommand($source['command'] ?? null);
        $check->checkAuth($source['auth'] ?? null);

        return $check->problems;
    }

    private function checkImage(mixed $image): void
    {
        if (! is_string($image) || trim($image) === '') {
            $this->problem('source.image', $image === null ? 'source_image_required' : 'source_image_invalid',
                'source.image is required: an image reference such as nginx:1.27, n8nio/n8n:latest or ghcr.io/owner/app:1.0.');

            return;
        }
        if (! ImageReference::isValid($image)) {
            $this->problem('source.image', 'source_image_invalid',
                "source.image '{$image}' is not an image reference: [registry/]repository[:tag][@digest], the repository in lower case.");
        }
    }

    private function checkPort(mixed $port): void
    {
        if ($port !== null && (! is_int($port) || $port < 1 || $port > 65535)) {
            $this->problem('source.port', 'source_port_invalid', 'source.port must be a port number from 1 to 65535.');
        }
    }

    private function checkVolumes(mixed $volumes): void
    {
        if ($volumes === null) {
            return;
        }
        if (! is_array($volumes) || ($volumes !== [] && array_is_list($volumes))) {
            $this->problem('source.volumes', 'source_volumes_must_be_object',
                'source.volumes must be an object of volume name => path in the container, for example {"data": "/home/node/.n8n"}.');

            return;
        }
        if (count($volumes) > self::MAX_VOLUMES) {
            $this->problem('source.volumes', 'source_volumes_too_many', 'source.volumes takes at most '.self::MAX_VOLUMES.' volumes.');
        }
        foreach ($volumes as $name => $path) {
            $this->checkVolume((string) $name, $path);
        }
        if (count(array_unique(array_filter($volumes, 'is_string'))) !== count($volumes)) {
            $this->problem('source.volumes', 'source_volumes_path_repeated', 'Two volumes in source.volumes name the same path.');
        }
    }

    private function checkVolume(string $name, mixed $path): void
    {
        if (preg_match(self::VOLUME_NAME, $name) !== 1) {
            $this->problem("source.volumes.{$name}", 'source_volume_name_invalid',
                'A volume name is 1-64 lower-case letters, digits, _ . or -, starting with a letter or a digit.');
        }
        if (! is_string($path) || ! self::isContainerPath($path)) {
            $this->problem("source.volumes.{$name}", 'source_volume_path_invalid',
                'A volume path is an absolute path in the container, such as /data, without .. or :.');
        }
    }

    private static function isContainerPath(string $path): bool
    {
        return str_starts_with($path, '/') && $path !== '/' && strlen($path) <= 255
            && ! str_contains($path, ':') && preg_match('#(^|/)\.\.(/|$)#', $path) !== 1 && preg_match('/[\x00-\x1F\x7F]/', $path) !== 1;
    }

    private function checkCommand(mixed $command): void
    {
        $valid = match (true) {
            $command === null => true,
            is_string($command) => trim($command) !== '' && strlen($command) <= self::MAX_COMMAND_LENGTH,
            is_array($command) => self::isArgumentList($command),
            default => false,
        };
        if (! $valid) {
            $this->problem('source.command', 'source_command_invalid',
                'source.command is the command the container starts with: a string, or a list of arguments such as ["start", "--port", "8080"].');
        }
    }

    /** @param array<mixed> $command */
    private static function isArgumentList(array $command): bool
    {
        if ($command === [] || ! array_is_list($command)) {
            return false;
        }
        foreach ($command as $argument) {
            if (! is_string($argument)) {
                return false;
            }
        }

        return strlen(implode(' ', $command)) <= self::MAX_COMMAND_LENGTH;
    }

    private function checkAuth(mixed $auth): void
    {
        if ($auth === null) {
            return;
        }
        if (! is_array($auth) || ($auth !== [] && array_is_list($auth))) {
            $this->problem('source.auth', 'source_auth_must_be_object',
                'source.auth must be an object, for example {"type": "token", "username": "bot", "token": "vault:<key>"}.');

            return;
        }
        foreach (array_keys($auth) as $key) {
            if (! in_array($key, self::AUTH_KEYS, true)) {
                $this->problem("source.auth.{$key}", 'unknown_field', "`{$key}` is not a key of an image source's auth; it takes: ".implode(', ', self::AUTH_KEYS).'.');
            }
        }
        $this->checkLogin($auth);
    }

    /** @param array<string, mixed> $auth */
    private function checkLogin(array $auth): void
    {
        $type = $auth['type'] ?? null;
        if ($type === 'none') {
            return;
        }
        if ($type !== 'token') {
            $this->problem('source.auth.type', $type === null ? 'source_auth_type_required' : 'source_auth_type_invalid',
                'source.auth.type of an image source is token, or none.');

            return;
        }
        $username = $auth['username'] ?? null;
        if (! is_string($username) || preg_match('/^\S{1,255}$/', $username) !== 1) {
            $this->problem('source.auth.username', 'source_auth_username_required', 'source.auth.username is the registry login name, with no spaces.');
        }
        $token = $auth['token'] ?? null;
        if (! is_string($token) || preg_match('/^\S{1,4096}$/', trim($token)) !== 1) {
            $this->problem('source.auth.token', 'source_auth_token_required',
                'source.auth.token is the registry token or password, or a vault:<key> of type registry_token, with no spaces.');
        }
    }

    private function problem(string $field, string $code, string $message): void
    {
        $this->problems[] = ['field' => $field, 'code' => $code, 'message' => $message];
    }
}
