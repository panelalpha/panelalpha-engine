<?php

namespace Tests\Integration\Deploy\Platform;

/**
 * A temporary checkout next to another account's directory, and links from the one into the other: what a tenant's
 * repository can commit to name a path the engine then reads or writes.
 */
trait OutsideTheProject
{
    private string $tree = '';

    private string $project = '';

    private string $outside = '';

    private function makeTree(): void
    {
        $this->tree = sys_get_temp_dir().'/pa-manifest-path-'.bin2hex(random_bytes(6));
        $this->project = $this->tree.'/alice/project';
        $this->outside = $this->tree.'/bob/project';
        mkdir($this->project, 0777, true);
        mkdir($this->outside, 0777, true);
        file_put_contents($this->outside.'/docker-compose.panelalpha.yml', "services:\n  app:\n    image: bob/secret:1\n");
        file_put_contents($this->outside.'/.env', "TOKEN=bob-secret\n");
        file_put_contents($this->outside.'/Dockerfile', "FROM bob/secret\n");
    }

    private function removeTree(): void
    {
        exec('rm -rf '.escapeshellarg($this->tree));
    }

    private function inProject(string $relative, string $contents = ''): void
    {
        $path = $this->project.'/'.$relative;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }

    private function dirInProject(string $relative): void
    {
        mkdir($this->project.'/'.$relative, 0777, true);
    }

    /** A link at $relative in the checkout, to $target. */
    private function linkInProject(string $relative, string $target): void
    {
        if (! is_dir(dirname($this->project.'/'.$relative))) {
            mkdir(dirname($this->project.'/'.$relative), 0777, true);
        }
        symlink($target, $this->project.'/'.$relative);
    }
}
