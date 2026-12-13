<?php

namespace Tests\Unit\System\Project\Deployment;

use PHPUnit\Framework\TestCase;

class DindDeployMechanicsTest extends TestCase
{
    private string $coreAppRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->coreAppRoot = dirname(__DIR__, 6) . '/core/app';
    }

    public function test_workflow_defaults_to_dind_deploy_mechanics_not_lib_user(): void
    {
        $source = file_get_contents($this->coreAppRoot . '/System/Project/Deployment/DeploymentWorkflow.php');
        $this->assertStringContainsString('DindDeployMechanics', $source);
        $this->assertStringNotContainsString('new LibUserDeployMechanics', $source);
    }

    public function test_dind_deploy_mechanics_never_forwards_to_lib_connect(): void
    {
        $source = file_get_contents($this->coreAppRoot . '/System/Project/Deployment/DindDeployMechanics.php');
        $this->assertStringNotContainsString('->connect()', $source);
        $this->assertStringNotContainsString('LibUserDeployMechanics', $source);
    }

    public function test_prepare_from_source_lives_on_dind_not_git_repository(): void
    {
        $dind = file_get_contents($this->coreAppRoot . '/System/Project/Dind.php');
        $this->assertStringContainsString('prepareFromSources', $dind);
        $this->assertStringContainsString('PrepareFromSource', $dind);

        $git = file_get_contents($this->coreAppRoot . '/System/Project/Dind/Source/GitRepository.php');
        $this->assertStringNotContainsString('PrepareFromSource', $git);
        $this->assertStringNotContainsString('DetectProjectStrategy', $git);
    }

    public function test_ingest_composes_git_clone_then_prepare(): void
    {
        $source = file_get_contents($this->coreAppRoot . '/System/Project/Deployment/DindDeployMechanics.php');
        $this->assertStringContainsString('preCheckFromSources', $source);
        $this->assertStringContainsString('cloneConfiguredRepository', $source);
        $this->assertStringContainsString('prepareFromSources', $source);
    }

    public function test_engine_artifact_exclude_is_written_after_ingest_and_after_checkout_rebuild_reprepare(): void
    {
        $source = file_get_contents($this->coreAppRoot . '/System/Project/Deployment/DindDeployMechanics.php');

        // ingestForWipeRebuild too: its re-clone starts from a fresh
        // .git/info/exclude, and nothing later in the rebuild writes the block.
        foreach (['ingestApplicationSource', 'reprepareApplicationFromCheckout', 'ingestForWipeRebuild'] as $method) {
            $body = $this->existingMethodBody($source, $method);
            $this->assertStringContainsString('$this->prepareApplication();', $body, "{$method} prepares and writes the block");
        }
        $preparing = $this->existingMethodBody($source, 'preparing');
        $prepare = strpos($preparing, 'prepareFromSources()');
        $exclude = strpos($preparing, 'excludeEngineArtifacts()');
        $this->assertNotFalse($prepare);
        $this->assertNotFalse($exclude);
        $this->assertGreaterThan($prepare, $exclude, 'the block is written after preparing the app');

        // Not only after a re-clone: a git_connect'd checkout rebuilt in place takes
        // the same method's other path, and its first push would lose the files.
        $wipe = $this->existingMethodBody($source, 'ingestForWipeRebuild');
        $this->assertSame(1, substr_count($wipe, 'prepareApplication()'));
        $this->assertStringNotContainsString('} else {', $wipe, 'the block is written on every path');

        $helper = $this->existingMethodBody($source, 'excludeEngineArtifacts');
        $this->assertStringContainsString('writeForDeploy()', $helper);
        $this->assertStringContainsString('EngineArtifactExclude::forProject', $helper);
    }

    /**
     * The build and the start write into the checkout (`site/`, compose env files), so the paths untracked before the
     * prepare are listed once per deploy and anything new is excluded after the start, whatever it returned.
     */
    public function test_what_the_build_and_start_wrote_is_excluded_after_the_start(): void
    {
        $source = file_get_contents($this->coreAppRoot . '/System/Project/Deployment/DindDeployMechanics.php');

        $prepare = self::methodBody($source, 'prepareApplication');
        $listed = strpos($prepare, '$this->listUntrackedBeforeDeploy()');
        $this->assertNotFalse($listed);
        $this->assertLessThan(strpos($prepare, '$this->preparing('), $listed, 'listed before anything is prepared');
        $this->assertStringContainsString('if ($excludeArtifacts)', $prepare, 'not for an archive');

        $once = self::methodBody($source, 'listUntrackedBeforeDeploy');
        $this->assertStringContainsString('untrackedBeforeDeploy()', $once);
        $this->assertStringContainsString('$this->untrackedListed', $once, 'another recipe\'s attempt does not list again');

        $start = self::methodBody($source, 'startApplication');
        $after = strpos($start, '$this->excludeWhatTheDeployWrote()');
        $this->assertNotFalse($after);
        $this->assertGreaterThan(strpos($start, 'recipeFallback()->start('), $after);
        $this->assertLessThan(strpos($start, "if ((\$result['exit_code']"), $after, 'whatever the start returned');

        $this->assertStringContainsString(
            '$this->excludeWhatTheDeployWrote()',
            self::methodBody($source, 'afterServing'),
            'and again once serving was checked, for what the app\'s start wrote meanwhile',
        );

        $helper = self::methodBody($source, 'excludeWhatTheDeployWrote');
        $this->assertStringContainsString('writeAfterDeploy($this->untrackedBeforeDeploy)', $helper);
    }

    private function existingMethodBody(string $source, string $method): string
    {
        $this->assertSame(1, preg_match('/function ' . $method . '\(.*?\r?\n    \}\r?\n/s', $source, $m), $method);

        return $m[0];
    }

    public function test_source_rebuild_uses_project_outer_helpers_and_wipe_ingest(): void
    {
        $source = file_get_contents($this->coreAppRoot . '/System/Project/Deployment/DindDeployMechanics.php');
        $this->assertStringContainsString('function syncHostingForSourceRebuild', $source);
        $this->assertStringContainsString('function ingestForWipeRebuild', $source);
        $this->assertStringContainsString('prepareLinuxIsolation', $source);
        $this->assertStringContainsString('recreateOuterCompose', $source);
        $this->assertStringContainsString('importProjectArchive', $source);
    }

    /** A slow archive import showed nothing between "Importing project archive" and the cloning stage. */
    public function test_the_archive_rebuild_says_each_silent_step(): void
    {
        $files = file_get_contents($this->coreAppRoot . '/System/Project/Dind/Source/Files.php');
        $body = self::methodBody($files, 'importProjectArchive');

        $milestones = [
            "info('Copying the project archive '.basename(\$archive->path).' into the stage directory')",
            "info('Unpacking the project archive')",
            "info('Writing the project archive into ~/project')",
        ];
        foreach ($milestones as $milestone) {
            $this->assertStringContainsString($milestone, $body);
        }

        $this->assertLessThan(strpos($body, '$this->stage('), strpos($body, $milestones[0]));
        $this->assertLessThan(strpos($body, '$this->extractAsAccount('), strpos($body, $milestones[1]));
        $this->assertLessThan(strpos($body, '$this->syncIntoProject('), strpos($body, $milestones[2]));

        $mechanics = file_get_contents($this->coreAppRoot . '/System/Project/Deployment/DindDeployMechanics.php');
        $sync = self::methodBody($mechanics, 'syncHostingForSourceRebuild');
        $this->assertMatchesRegularExpression("/info\\([^)]*\\).*prepareLinuxIsolation\\(\\)/s", $sync);
        $this->assertMatchesRegularExpression("/info\\([^)]*\\).*recreateOuterCompose\\(\\)/s", $sync);
    }

    // The bare "prepareFromSources appears somewhere" assertion above stays green even if the
    // git-clone branch of ingestForWipeRebuild forgets to bootstrap, because the else branch and
    // reprepareApplicationFromCheckout() also call it. Check the git branch specifically.
    public function test_wipe_rebuild_bootstraps_the_checkout_after_recloning_it(): void
    {
        $source = file_get_contents(
            $this->coreAppRoot . '/System/Project/Deployment/DindDeployMechanics.php'
        );

        $body = self::methodBody($source, 'ingestForWipeRebuild');

        $clone = strpos($body, 'cloneConfiguredRepository');
        $this->assertNotFalse($clone, 'The wipe rebuild is expected to re-clone the repository.');
        $this->assertGreaterThan(
            $clone,
            (int) strpos($body, 'prepareApplication'),
            'ingestForWipeRebuild re-clones over the directory the app config wrote into '
            . 'but never bootstraps the checkout again.'
        );
    }

    // A git rebuild hands the stop to the clone, which runs it only once the new source is fetched.
    public function test_git_rebuild_stops_the_app_only_after_the_clone(): void
    {
        $source = file_get_contents(
            $this->coreAppRoot . '/System/Project/Deployment/DindDeployMechanics.php'
        );

        $sync = self::methodBody($source, 'syncHostingForSourceRebuild');
        $this->assertStringContainsString('if (! $this->reclonesOnRebuild($zipPath))', $sync);

        $ingest = self::methodBody($source, 'ingestForWipeRebuild');
        $this->assertMatchesRegularExpression(
            '/cloneConfiguredRepository\(\s*fn \(\) => \$this->stopApplicationBeforeWipe\(\)/',
            $ingest
        );
    }

    // A wipe rebuild deletes ~/project while containers may still be bind-mounted under it;
    // the app must be stopped first or those mounts go stale.
    public function test_wipe_rebuild_stops_the_app_before_deleting_its_directory(): void
    {
        $source = file_get_contents(
            $this->coreAppRoot . '/System/Project/Deployment/DindDeployMechanics.php'
        );

        $body = self::methodBody($source, 'syncHostingForSourceRebuild');
        $this->assertNotSame('', $body, 'syncHostingForSourceRebuild() is the wipe step; it should still exist.');

        $stopAt = strpos($body, 'stopApplicationBeforeWipe');
        $this->assertNotFalse($stopAt, 'syncHostingForSourceRebuild() should stop the app before clearing ~/project.');

        $isolationAt = strpos($body, 'prepareLinuxIsolation');
        $this->assertNotFalse($isolationAt, 'prepareLinuxIsolation missing from the wipe step.');
        $this->assertLessThan(
            $isolationAt,
            $stopAt,
            'The app has to be stopped before the project directory is cleared.'
        );

        $stop = self::methodBody($source, 'stopApplicationBeforeWipe');
        $this->assertStringContainsString("'down'", $stop, 'The pre-wipe stop should bring the inner compose project down.');
        $this->assertStringNotContainsString(
            "'-v'",
            $stop,
            "The pre-wipe stop must not pass -v; that removes the account's named volumes."
        );
    }

    // The archive a deploy reads is gone by the end of the import that reads it: no cleanup is left to run once the
    // deploy has reported itself finished, when the project may still answer busy and a client may already upload.
    public function test_the_archive_a_deploy_read_is_removed_before_the_deploy_reports_finished(): void
    {
        $files = file_get_contents($this->coreAppRoot . '/System/Project/Dind/Source/Files.php');
        $import = self::methodBody($files, 'importProjectArchive');
        $this->assertStringContainsString('$this->removeConsumedArchive(', $import);
        $this->assertLessThan(
            strpos($import, '} finally {'),
            strpos($import, '$this->removeConsumedArchive('),
            'the import removes it itself, not a step that runs after the deploy'
        );

        $workflow = file_get_contents($this->coreAppRoot . '/System/Project/Deployment/DeploymentWorkflow.php');
        $prepare = self::methodBody($workflow, 'prepareSourceRebuild');
        $this->assertStringContainsString('syncHostingForSourceRebuild', $prepare, 'the import is the prepare stage');
        $this->assertLessThan(
            strpos($workflow, 'finishSourceRebuildServing('),
            strpos($workflow, '$this->prepareSourceRebuild('),
            'the prepare stage, with the import and its removal, runs before the deploy is finished'
        );
    }

    // A clean deploy is recorded through User::markDeploySucceeded(), which stores the empty
    // warnings list along with the status; writing the status by hand is how the list went
    // missing in the first place.
    public function test_persist_success_records_through_the_model_helper(): void
    {
        $source = file_get_contents(
            $this->coreAppRoot . '/System/Project/Deployment/DindDeployMechanics.php'
        );

        $body = self::methodBody($source, 'persistSuccess');
        $this->assertStringContainsString('markDeploySucceeded()', $body);
        $this->assertStringNotContainsString("'deployment_status'", $body);
    }

    // Ends at the next method of any visibility, so a private method after the target
    // doesn't get swallowed into the body and pass an assertion for the wrong reason.
    private static function methodBody(string $source, string $method): string
    {
        $start = strpos($source, "function {$method}(");
        if ($start === false) {
            return '';
        }

        preg_match(
            '/\n    (?:public|protected|private)(?: static)? function /',
            $source,
            $match,
            PREG_OFFSET_CAPTURE,
            $start + 10
        );
        $end = $match[0][1] ?? false;

        return $end === false ? substr($source, $start) : substr($source, $start, $end - $start);
    }
}
