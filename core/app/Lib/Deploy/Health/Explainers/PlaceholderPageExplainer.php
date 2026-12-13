<?php

namespace App\Lib\Deploy\Health\Explainers;

use App\Lib\Deploy\Detect\PlaceholderPage;
use App\Lib\Deploy\Health\Explainer;
use App\Lib\Deploy\Health\ProbedResponse;
use App\Lib\Deploy\Platform\ProjectContext;

/**
 * Why the engine's own page is served: an empty account is supposed to show it, while files nothing claimed are the real
 * failure. Told apart by the engine's own scaffolding, as {@see PlaceholderPage::supersededIndex()} does for the pipeline.
 */
final class PlaceholderPageExplainer implements Explainer
{
    private const LISTED = 8;

    public function id(): string
    {
        return 'placeholder-page';
    }

    public function explain(ProjectContext $context, ProbedResponse $response): array
    {
        $entries = self::projectEntries($context->projectDir);

        if ($entries === []) {
            return [
                'detail' => '~/project is empty, so this is the welcome page a new account starts with.',
                'fix' => 'Deploy an application into the project.',
            ];
        }

        return [
            'detail' => '~/project holds '.self::counted($entries)
                .' at its top level, so an application was uploaded and no recipe recognised it ('.self::listed($entries).').',
            'fix' => 'The deploy log says why nothing matched: its detected project type is "Unknown", and the warnings after it '
                .'give the reason. Add the files the application needs, or a Dockerfile that builds it, and deploy again.',
        ];
    }

    /** What ~/project holds at its top level, as the deploy log of an unrecognised project says it. */
    public static function holding(string $projectDir): string
    {
        $entries = self::projectEntries($projectDir);

        return $entries === []
            ? '~/project is empty.'
            : '~/project holds '.self::counted($entries).' at its top level: '.self::listed($entries).'.';
    }

    /** @param  list<string>  $entries */
    private static function counted(array $entries): string
    {
        return count($entries).' '.(count($entries) === 1 ? 'entry' : 'entries');
    }

    /**
     * A repository of hundreds of entries is named by its first few, so the warning stays a sentence.
     *
     * @param  list<string>  $entries
     */
    private static function listed(array $entries): string
    {
        sort($entries);
        $shown = array_slice($entries, 0, self::LISTED);
        $more = count($entries) - count($shown);

        return implode(', ', $shown).($more > 0 ? " and {$more} more" : '');
    }

    /**
     * Files and folders directly in ~/project that are not the engine's own scaffolding: what is inside them is not counted.
     *
     * @return list<string>
     */
    private static function projectEntries(string $projectDir): array
    {
        $entries = [];
        foreach (ProjectContext::entries($projectDir) as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }
            if (! PlaceholderPage::isScaffolding($projectDir, $entry)) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }
}
