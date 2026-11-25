<?php

namespace App\Lib\Deploy\Platform\Serve;

/** The resolvers a manifest's `serve_from` names, by name; a decision whose recipe names none gets {@see GenericServe}. */
final class ServeResolvers
{
    /** @var array<string, class-string<FrameworkServe>> */
    private const FRAMEWORKS = [
        'nextjs' => NextjsServe::class,
        'sveltekit' => SvelteKitServe::class,
        'astro' => AstroServe::class,
        'nitro' => NitroServe::class,
        'react-router' => ReactRouterServe::class,
    ];

    /** The decision key detection records the recipe's `serve_from` under. */
    public const DECISION_KEY = 'serve_from';

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::FRAMEWORKS);
    }

    public static function isName(string $name): bool
    {
        return isset(self::FRAMEWORKS[$name]);
    }

    public static function named(string $name): FrameworkServe
    {
        $class = self::FRAMEWORKS[$name] ?? throw new \InvalidArgumentException("No serve resolver is named '{$name}'");

        return new $class;
    }

    /** @param  array<string, mixed>  $decision */
    public static function forDecision(array $decision): ServeResolver
    {
        $name = $decision[self::DECISION_KEY] ?? null;

        return is_string($name) && self::isName($name) ? self::named($name) : new GenericServe;
    }
}
