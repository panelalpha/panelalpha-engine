<?php

namespace App\Lib\Deploy\CacheManager;

/**
 * A PanelAlpha-owned `python:*-slim` derivative with the headers a source build needs, baked once on the host.
 * A deploy waits for it, unlike Ruby's: Python has no per-project Dockerfile to install them in.
 */
final class PythonBaseImage extends RuntimeBaseImage
{
    protected const RUNTIME = 'python';

    /**
     * Twenty, where Ruby stops at eight: a Python project over the cap deploys on
     * the stock `python:*-slim`, with no compiler or pkg-config for its C
     * extensions. An ordinary manifest (psycopg, mysqlclient, lxml, cryptography,
     * python-ldap) plus the four packages every project gets already passes twelve.
     *
     * @var int
     */
    public const MAX_PACKAGES = 20;
}
