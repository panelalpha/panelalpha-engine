<?php

namespace App\System\Privileged;

/** Root docker commands as quoted shell lines, for use inside a pipeline. */
final class RootDockerLines
{
    private const AREA = 'lines';

    public function inspectImage(string $image): string
    {
        return $this->docker(__FUNCTION__, [Arguments::image($image)]);
    }

    public function imageLabel(string $image, string $label): string
    {
        return $this->docker(__FUNCTION__, [Arguments::image($image), Arguments::name($label)]);
    }

    public function pullQuietly(string $image): string
    {
        return $this->docker(__FUNCTION__, [Arguments::image($image)]);
    }

    public function pushQuietly(string $image): string
    {
        return $this->docker(__FUNCTION__, [Arguments::image($image)]);
    }

    public function tag(string $source, string $target): string
    {
        return $this->docker(__FUNCTION__, [Arguments::image($source), Arguments::image($target)]);
    }

    public function removeImage(string $image): string
    {
        return $this->docker(__FUNCTION__, [Arguments::image($image)]);
    }

    /**
     * The broker renders the shared PHP base's Dockerfile from these values.
     *
     * @param  list<string>  $extras
     * @param  list<string>  $packages
     */
    public function buildPhpBaseImage(string $tag, bool $pull, string $phpImage, array $extras, array $packages): string
    {
        return $this->build(__FUNCTION__, $tag, $pull, [
            Arguments::image($phpImage),
            ...ActionValues::items(array_map(Arguments::name(...), $extras)),
            ...ActionValues::items(array_map(Arguments::aptPackage(...), $packages)),
        ]);
    }

    /** @param  list<string>  $packages */
    public function buildRubyBaseImage(string $tag, bool $pull, string $rubyImage, array $packages): string
    {
        return $this->build(__FUNCTION__, $tag, $pull, $this->withPackages($rubyImage, $packages));
    }

    /** @param  list<string>  $packages */
    public function buildPythonBaseImage(string $tag, bool $pull, string $pythonImage, array $packages): string
    {
        return $this->build(__FUNCTION__, $tag, $pull, $this->withPackages($pythonImage, $packages));
    }

    public function buildNodeBuildImage(string $tag, bool $pull, string $image, string $nodeImage): string
    {
        return $this->build(__FUNCTION__, $tag, $pull, [Arguments::image($image), Arguments::image($nodeImage)]);
    }

    /** @param  list<string>  $packages */
    public function buildToolsImage(string $tag, bool $pull, string $image, array $packages): string
    {
        return $this->build(__FUNCTION__, $tag, $pull, $this->withPackages($image, $packages));
    }

    public function buildQuietly(string $tag, string $context): string
    {
        return $this->docker(__FUNCTION__, [Arguments::image($tag), Arguments::path($context)]);
    }

    public function isRunning(string $container): string
    {
        return $this->docker(__FUNCTION__, [Arguments::name($container)]);
    }

    /** @param  list<string>  $values */
    private function build(string $action, string $tag, bool $pull, array $values): string
    {
        return $this->docker($action, [Arguments::image($tag), $pull ? 'pull' : '', ...$values]);
    }

    /**
     * @param  list<string>  $packages
     * @return list<string>
     */
    private function withPackages(string $image, array $packages): array
    {
        return [Arguments::image($image), ...ActionValues::items(array_map(Arguments::aptPackage(...), $packages))];
    }

    /** @param  list<string>  $values */
    private function docker(string $action, array $values): string
    {
        return Root::actionLine(self::AREA, $action, $values);
    }
}
