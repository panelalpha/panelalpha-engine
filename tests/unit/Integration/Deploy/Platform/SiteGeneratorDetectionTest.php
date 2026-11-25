<?php

namespace Tests\Integration\Deploy\Platform;

use App\Lib\Deploy\DetectProjectStrategy;
use PHPUnit\Framework\TestCase;

/**
 * Sites a generator builds are built and served from its output folder: hugoDocs was a Go program (`no Go files in
 * /app`), poole/lanyon a folder of raw Liquid tags, and Gatsby, Docusaurus and v8.dev ran their `start` script, a dev
 * server on localhost or an unrouted port, so `/` answered 502.
 */
class SiteGeneratorDetectionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/site-generator-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function test_a_hugo_site_with_a_module_go_mod_is_hugo_not_go(): void
    {
        $this->write('hugo.toml', "baseURL = 'https://gohugo.io/'\n");
        $this->write('go.mod', "module github.com/gohugoio/hugoDocs\n\ngo 1.26.0\n");
        $this->write('package.json', '{"devDependencies":{"tailwindcss":"~4.1.18"}}');

        $decision = $this->detect();

        $this->assertSame(['hugo', 'nginx', 'public', 'ghcr.io/gohugoio/hugo:v0.170.1'], [
            $decision['strategy'], $decision['runtime'], $decision['output_directory'], $decision['image'],
        ]);
        $this->assertSame('npm install --no-audit --no-fund', $decision['install_command']);
        $this->assertSame('hugo --gc --minify --baseURL /', $decision['build_command']);
    }

    public function test_a_hugo_site_on_config_toml_is_recognised_by_its_layout(): void
    {
        $this->write('config.toml', "theme = 'ananke'\n");
        $this->write('archetypes/default.md', "---\n---\n");

        $this->assertSame('hugo', $this->detect()['strategy']);
    }

    public function test_a_hugo_site_split_into_config_default_is_hugo(): void
    {
        $this->write('config/_default/module.toml', "[[imports]]\npath = 'github.com/CaiJimmy/hugo-theme-stack/v3'\n");
        $this->write('go.mod', "module example.com/site\n\ngo 1.21\n");

        $this->assertSame('hugo', $this->detect()['strategy']);
    }

    public function test_a_go_program_with_a_config_toml_stays_go(): void
    {
        $this->write('go.mod', "module example.com/app\n\ngo 1.22\n");
        $this->write('main.go', "package main\n\nfunc main() {}\n");
        $this->write('config.toml', "port = 8080\n");

        $this->assertSame('go', $this->detect()['strategy']);
    }

    public function test_a_jekyll_site_without_a_gemfile_is_jekyll_not_static(): void
    {
        $this->write('_config.yml', "title: Lanyon\n");
        $this->write('index.html', "---\nlayout: default\n---\n{% for post in paginator.posts %}{% endfor %}\n");
        $this->write('_layouts/default.html', '{{ content }}');

        $decision = $this->detect();

        $this->assertSame(['jekyll', 'nginx', '_site'], [$decision['strategy'], $decision['runtime'], $decision['output_directory']]);
        $this->assertSame('gem install github-pages --no-document', $decision['install_command']);
    }

    public function test_a_jekyll_theme_gem_builds_its_demo_site_from_its_bundle(): void
    {
        $this->write('_config.yml', "title: minima\n");
        $this->write('Gemfile', "source \"https://rubygems.org\"\ngemspec\n");
        $this->write('_layouts/home.html', '{{ content }}');

        $decision = $this->detect();

        $this->assertSame('jekyll', $decision['strategy']);
        $this->assertSame(
            'printf \'url: ""\\nbaseurl: ""\\n\' > /tmp/panelalpha-jekyll.yml && bundle exec jekyll build '
                .'--config "$(ls _config.yml _config.yaml _config.toml 2>/dev/null | head -n1)",/tmp/panelalpha-jekyll.yml',
            $decision['build_command']
        );
    }

    public function test_a_plain_site_with_an_unrelated_config_yml_stays_static(): void
    {
        $this->write('_config.yml', "exclude: [README.md]\n");
        $this->write('index.html', '<!doctype html><title>x</title>');

        $this->assertSame('static', $this->detect()['strategy']);
    }

    public function test_gatsby_is_built_into_public_instead_of_running_gatsby_develop(): void
    {
        $this->node(['build' => 'gatsby build', 'start' => 'gatsby develop'], ['gatsby' => '^5.0.0']);
        $this->write('gatsby-config.js', "module.exports = {};\n");

        $this->assertBuilt('gatsby', 'public', 'npm run build');
    }

    public function test_docusaurus_is_built_into_build_instead_of_running_docusaurus_start(): void
    {
        $this->node(['build' => 'docusaurus build', 'start' => 'docusaurus start'], ['@docusaurus/core' => '^3.0.0']);
        $this->write('docusaurus.config.ts', "export default {};\n");

        $this->assertBuilt('docusaurus', 'build', 'npm run build');
    }

    public function test_eleventy_is_built_into_the_configs_output_directory(): void
    {
        $this->node(['build' => 'npm run eleventy', 'eleventy' => 'eleventy', 'start' => 'http-server dist -p 9001'], ['@11ty/eleventy' => '^3.1.2']);
        $this->write('.eleventy.js', "module.exports = () => ({\n  dir: {\n    input: 'src',\n    output: 'dist',\n  },\n});\n");

        $this->assertBuilt('eleventy', 'dist', 'npm run build');
    }

    public function test_eleventys_commented_out_output_is_not_the_output_directory(): void
    {
        $this->node(['build' => 'eleventy'], ['@11ty/eleventy' => '^3.1.2']);
        $this->write('eleventy.config.js', "export default function () {\n  return { dir: {\n    input: 'src',\n    // output: 'public',\n  } };\n}\n");

        $this->assertSame('_site', $this->detect()['output_directory']);
    }

    public function test_eleventy_without_an_output_writes_site(): void
    {
        $this->node(['start' => 'eleventy --serve'], ['@11ty/eleventy' => '^3.0.0']);

        $this->assertBuilt('eleventy', '_site', 'npx @11ty/eleventy');
    }

    public function test_eleventys_output_flag_in_the_build_script_wins(): void
    {
        $this->node(['build' => 'npx @11ty/eleventy --output=public'], ['@11ty/eleventy' => '^3.0.0']);
        $this->write('eleventy.config.js', "export default function () { return { dir: { output: 'dist' } }; }\n");

        $this->assertSame('public', $this->detect()['output_directory']);
    }

    public function test_vitepress_at_the_root_is_built_into_its_dist(): void
    {
        $this->node(['build' => 'vitepress build'], ['vitepress' => '^1.6.0']);
        $this->write('.vitepress/config.mts', "export default {};\n");

        $this->assertBuilt('vitepress', '.vitepress/dist', 'npm run build');
    }

    public function test_vitepress_under_docs_is_built_there(): void
    {
        $this->node(['docs:build' => 'vitepress build docs', 'docs:dev' => 'vitepress dev docs'], ['vitepress' => '^1.6.0']);
        $this->write('docs/.vitepress/config.mts', "export default {};\n");

        $this->assertBuilt('vitepress', 'docs/.vitepress/dist', 'npx vitepress build docs');
    }

    public function test_a_node_server_is_still_node(): void
    {
        $this->node(['start' => 'node server.js'], ['express' => '^4.0.0']);
        $this->write('server.js', "require('express')().listen(3000);\n");

        $this->assertNotContains($this->detect()['strategy'], ['gatsby', 'docusaurus', 'eleventy', 'vitepress']);
    }

    private function assertBuilt(string $strategy, string $output, string $build): void
    {
        $decision = $this->detect();

        $this->assertSame(
            [$strategy, 'nginx', $output, $build, ''],
            [$decision['strategy'], $decision['runtime'], $decision['output_directory'], $decision['build_command'], $decision['start_command']]
        );
    }

    /**
     * @param  array<string, string>  $scripts
     * @param  array<string, string>  $dependencies
     */
    private function node(array $scripts, array $dependencies): void
    {
        $this->write('package.json', (string) json_encode(['name' => 'site', 'scripts' => $scripts, 'dependencies' => $dependencies]));
        $this->write('package-lock.json', '{"lockfileVersion":3}');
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
