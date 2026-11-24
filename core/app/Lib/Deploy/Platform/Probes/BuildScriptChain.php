<?php

namespace App\Lib\Deploy\Platform\Probes;

/**
 * The scripts a build runs: the given bodies, then each script they run by `npm run x` / `pnpm x` / `yarn x` / `bun x`,
 * breadth first, each once.
 */
final class BuildScriptChain
{
    /**
     * @param  array<string, mixed>  $scripts  package.json `scripts`
     * @param  array<string, string>  $start  script name => body, where the walk begins
     * @return list<string>
     */
    public static function bodies(array $scripts, array $start): array
    {
        $bodies = [];
        $pending = array_values($start);
        $seen = array_fill_keys(array_keys($start), true);
        while ($pending !== []) {
            $body = (string) array_shift($pending);
            $bodies[] = $body;
            preg_match_all('/\b(?:npm\s+run(?:-script)?|(?:pnpm|yarn|bun)(?:\s+run)?)\s+([\w:.-]+)/', $body, $m);
            foreach ($m[1] as $name) {
                if (! isset($seen[$name]) && is_string($scripts[$name] ?? null)) {
                    $seen[$name] = true;
                    $pending[] = $scripts[$name];
                }
            }
        }

        return $bodies;
    }
}
