<?php

namespace App\Exceptions;

use App\Models\BackupContainer;

/** A write into, or a delete from, a read-only backup store; HTTP answers it 409 with {@see self::CODE} and the store's name. */
class BackupContainerReadOnlyException extends \RuntimeException
{
    public const CODE = 'backup_container_read_only';

    public function __construct(public readonly string $container, string $refused)
    {
        parent::__construct(
            "Backup container '{$container}' is read-only: {$refused}. Nothing is written into it or deleted from it "
            .'until `read_only` is turned off.',
            409
        );
    }

    public static function of(BackupContainer $container, string $refused): self
    {
        return new self($container->name, $refused);
    }
}
