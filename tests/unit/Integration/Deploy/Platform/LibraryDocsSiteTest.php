<?php

namespace Tests\Integration\Deploy\Platform;

use App\Lib\Deploy\DetectProjectStrategy;
use App\Lib\Deploy\Inspect\AppInspector;
use PHPUnit\Framework\TestCase;

/**
 * A library repository is deployed as its documentation site, the one folder of docs/, website/, site/,
 * documentation/ and www/ a site generator claims, as the app root: jekyll/jekyll served a PHP test fixture, and
 * vite the placeholder. Several sites are not guessed between, and a root that runs something keeps it.
 */
class LibraryDocsSiteTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/library-docs-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function test_a_gems_jekyll_site_in_docs_is_deployed_as_its_app_root(): void
    {
        $this->gem();
        $this->jekyllSite('docs');

        $decision = $this->detect();

        $this->assertSame(
            ['jekyll', 'docs', '_site', 'gem install github-pages --no-document'],
            [$decision['strategy'], $decision['app_root'], $decision['output_directory'], $decision['install_command']]
        );
        $this->assertSame([['app_root' => 'docs', 'platform' => 'jekyll', 'label' => 'Jekyll']], $decision['docs_sites']);
    }

    public function test_a_published_npm_packages_docusaurus_site_is_deployed_from_website(): void
    {
        $this->write('package.json', '{"name":"prettier","main":"./index.cjs","files":["index.cjs"],"scripts":{"build":"node build.js"}}');
        $this->docusaurusSite('website');

        $decision = $this->detect();

        $this->assertSame(['docusaurus', 'website', 'build'], [$decision['strategy'], $decision['app_root'], $decision['output_directory']]);
    }

    public function test_a_workspace_of_packages_whose_root_runs_nothing_is_deployed_as_its_vitepress_docs(): void
    {
        $this->write('package.json', '{"name":"@vitejs/vite-monorepo","private":true,"scripts":{"build":"pnpm -r build"}}');
        $this->write('pnpm-workspace.yaml', "packages:\n  - 'packages/*'\n  - docs\n");
        $this->write('docs/package.json', '{"name":"docs","private":true,"scripts":{"docs-build":"vitepress build"},"devDependencies":{"vitepress":"^2.0.0"}}');
        $this->write('docs/.vitepress/config.ts', "export default {};\n");

        $decision = $this->detect();

        $this->assertSame(
            ['vitepress', 'docs', '.vitepress/dist', 'npx vitepress build'],
            [$decision['strategy'], $decision['app_root'], $decision['output_directory'], $decision['build_command']]
        );
    }

    /** vitejs/vite: docs/ is a member of the pnpm workspace and has no lockfile, so `npm install` there misses what it imports. */
    public function test_a_workspace_members_site_without_a_lockfile_installs_the_workspace_at_the_root(): void
    {
        $this->pnpmWorkspaceWithDocs("lockfileVersion: '9.0'\n");

        $decision = $this->detect();

        $this->assertStringContainsString('pnpm install --frozen-lockfile', $decision['install_command']);
        $this->assertSame(
            ['docs', "cd 'docs' && npx vitepress build", 'pnpm', true],
            [$decision['app_root'], $decision['build_command'], $decision['package_manager'], $decision['installs_workspace']]
        );
        $this->assertSame(['1', '1'], [$decision['env']['PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD'], $decision['env']['PUPPETEER_SKIP_DOWNLOAD']]);
        $this->assertSame($decision['install_command'], AppInspector::inspect($this->dir)['application']['stages']['build'][0]['run']);
    }

    /** vite's docs run vite itself: the root's overrides link it to packages/vite, which only the root's build builds. */
    public function test_a_site_the_lockfile_resolves_to_a_workspace_package_builds_the_workspace_first(): void
    {
        $this->pnpmWorkspaceWithDocs(
            "lockfileVersion: '9.0'\n\nimporters:\n\n  .:\n    devDependencies:\n      typescript:\n        specifier: ~6.0.3\n        version: 6.0.3\n\n"
            ."  docs:\n    devDependencies:\n      vitepress-plugin-group-icons:\n        specifier: ^1.8.2\n        version: 1.8.2(vite@packages+vite)\n\n"
            ."  packages/vite:\n    dependencies:\n      esbuild:\n        specifier: ^0.25.0\n        version: 0.25.0\n"
        );
        $this->write('packages/vite/package.json', '{"name":"vite","version":"8.0.0"}');

        $this->assertSame("pnpm run build && cd 'docs' && npx vitepress build", $this->detect()['build_command']);
    }

    /** jestjs/jest: website/ is a Yarn workspace whose dependencies only the root's yarn.lock pins. */
    public function test_a_yarn_workspace_website_installs_from_the_roots_lockfile(): void
    {
        $this->write('package.json', '{"private":true,"workspaces":["packages/*","website"],"packageManager":"yarn@4.18.0","scripts":{"build":"node scripts/build.mjs"}}');
        $this->write('yarn.lock', "__metadata:\n  version: 8\n");
        $this->docusaurusSite('website');

        $decision = $this->detect();

        $this->assertStringEndsWith('yarn install --immutable', $decision['install_command']);
        $this->assertSame(['website', "cd 'website' && npm run build"], [$decision['app_root'], $decision['build_command']]);
    }

    public function test_a_workspace_site_with_its_own_lockfile_installs_and_builds_in_its_folder(): void
    {
        $this->write('package.json', '{"private":true,"workspaces":["packages/*","website"]}');
        $this->write('package-lock.json', '{}');
        $this->docusaurusSite('website');
        $this->write('website/package-lock.json', '{}');

        $decision = $this->detect();

        $this->assertSame(
            ['website', 'HUSKY=0 LEFTHOOK=0 CI=1 npm ci --no-audit --no-fund', 'npm run build'],
            [$decision['app_root'], $decision['install_command'], $decision['build_command']]
        );
        $this->assertArrayNotHasKey('installs_workspace', $decision);
    }

    public function test_a_python_package_with_nothing_to_start_is_deployed_as_its_docs_folder_site(): void
    {
        $this->write('pyproject.toml', "[project]\nname = 'lib'\n");
        $this->write('lib/__init__.py', '');
        $this->write('docs/mkdocs.yml', "site_name: lib\n");
        $this->write('docs/requirements.txt', "mkdocs\n");

        $decision = $this->detect();

        $this->assertSame(['mkdocs', 'docs'], [$decision['strategy'], $decision['app_root']]);
        $this->assertSame('python -m venv /tmp/mkdocs && /tmp/mkdocs/bin/pip install -r requirements.txt', $decision['install_command']);
    }

    public function test_several_sites_are_named_and_none_is_chosen(): void
    {
        $this->gem();
        $this->jekyllSite('docs');
        $this->docusaurusSite('website');

        $decision = $this->detect();

        $this->assertSame(['fallback', ''], [$decision['strategy'], $decision['app_root'] ?? '']);
        $this->assertSame(['docs', 'website'], array_column($decision['docs_sites'], 'app_root'));
        $this->assertStringContainsString(
            'documentation sites in docs/ (Jekyll) and website/ (Docusaurus); deploying none of them',
            (string) AppInspector::inspect($this->dir)['application']['issue']['message']
        );
    }

    public function test_an_application_at_the_root_keeps_its_own_recipe(): void
    {
        $this->write('package.json', '{"name":"api","main":"server.js","scripts":{"start":"node server.js"}}');
        $this->write('server.js', "require('http').createServer().listen(3000);\n");
        $this->jekyllSite('docs');

        $decision = $this->detect();

        $this->assertSame('node', $decision['strategy']);
        $this->assertArrayNotHasKey('docs_sites', $decision);
    }

    public function test_a_workspace_whose_root_starts_something_keeps_it(): void
    {
        $this->write('package.json', '{"name":"docusaurus-monorepo","private":true,"workspaces":["packages/*","website"],"scripts":{"start":"yarn start:website"}}');
        $this->docusaurusSite('website');

        $this->assertNotSame('website', $this->detect()['app_root'] ?? '');
    }

    public function test_a_library_that_ships_a_dockerfile_keeps_it(): void
    {
        $this->gem();
        $this->write('Dockerfile', "FROM ruby:3.3\nCOPY . .\nCMD [\"rake\"]\n");
        $this->jekyllSite('docs');

        $this->assertSame('dockerfile', $this->detect()['strategy']);
    }

    public function test_a_docs_folder_of_plain_markdown_is_no_site(): void
    {
        $this->gem();
        $this->write('docs/usage.md', "# Usage\n");

        $decision = $this->detect();

        $this->assertSame('fallback', $decision['strategy']);
        $this->assertArrayNotHasKey('docs_sites', $decision);
    }

    /** The root's Gemfile is not the site's: its stages resolve in docs/, as the build runs there. */
    public function test_inspect_reports_the_app_root_and_the_sites_own_commands(): void
    {
        $this->gem();
        $this->jekyllSite('docs');

        $application = AppInspector::inspect($this->dir)['application'];

        $this->assertSame(['docs', 'deployable'], [$application['app_root'], $application['verdict']]);
        $this->assertSame('docs', $application['docs_sites'][0]['app_root']);
        $this->assertSame(['github-pages-install'], array_values(array_intersect(
            array_column($application['stages']['build'], 'id'),
            ['bundle-install', 'github-pages-install']
        )));
    }

    /** jekyll/jekyll keeps a fixture page in test/source/, which is no entry point of the repository's own. */
    private function gem(): void
    {
        $this->write('jekyll.gemspec', "Gem::Specification.new do |s|\n  s.name = 'jekyll'\nend\n");
        $this->write('Gemfile', "source 'https://rubygems.org'\ngemspec\n");
        $this->write('lib/jekyll.rb', "module Jekyll; end\n");
        $this->write('test/source/dynamic_file.php', "<?php echo 'fixture';\n");
    }

    private function jekyllSite(string $folder): void
    {
        $this->write($folder.'/_config.yml', "title: Jekyll\n");
        $this->write($folder.'/_layouts/default.html', '{{ content }}');
    }

    private function pnpmWorkspaceWithDocs(string $lockfile): void
    {
        $this->write('package.json', '{"name":"@vitejs/vite-monorepo","private":true,"scripts":{"build":"pnpm -r --filter=./packages/* run build"}}');
        $this->write('pnpm-workspace.yaml', "packages:\n  - 'packages/*'\n  - docs\n");
        $this->write('pnpm-lock.yaml', $lockfile);
        $this->write('docs/package.json', '{"name":"docs","private":true,"devDependencies":{"vitepress":"^2.0.0"}}');
        $this->write('docs/.vitepress/config.ts', "export default {};\n");
    }

    private function docusaurusSite(string $folder): void
    {
        $this->write($folder.'/package.json', '{"name":"website","private":true,"scripts":{"build":"docusaurus build"},"dependencies":{"@docusaurus/core":"^3.0.0"}}');
        $this->write($folder.'/docusaurus.config.js', "module.exports = {};\n");
    }

    /** @return array<string, mixed> */
    private function detect(): array
    {
        return DetectProjectStrategy::detect($this->dir);
    }

    private function write(string $relative, string $contents): void
    {
        $path = $this->dir.'/'.$relative;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }
}
