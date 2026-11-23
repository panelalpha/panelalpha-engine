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
     * Twenty, where Ruby stops at eight, because the fallback the parent's cap
     * assumes does not exist here: a Ruby project over the cap installs the
     * packages itself in its Dockerfile, while a Python project over it deploys
     * on the stock `python:*-slim` — no compiler, no pkg-config, every C
     * extension dead. Twelve was one short of an ordinary manifest:
     * PowerDNS-Admin's requirements.txt names psycopg, mysqlclient, lxml,
     * PyYAML, cryptography and python-ldap, which with the four packages every
     * project gets is thirteen, so its deploy ran on the stock image and died on
     * `/bin/sh: 1: pkg-config: not found` before pip reached a compiler.
     *
     * @var int
     */
    public const MAX_PACKAGES = 20;
}
