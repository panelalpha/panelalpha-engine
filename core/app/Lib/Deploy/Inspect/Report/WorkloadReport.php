<?php

namespace App\Lib\Deploy\Inspect\Report;

use App\Lib\Deploy\Platform\AppConfig\AppConfig;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\PythonRuntime;
use App\Lib\Deploy\Platform\Runtime\Ruby\Gemfile;
use App\Lib\Deploy\Workload\Workload;

/**
 * Whether the project looks like a worker: it names no port anywhere and depends on a bot or queue library, with no web
 * framework beside it. Only ever a suggestion: a guess that hid a real web app's missing port would be worse than the
 * deploy that fails to find it.
 */
final class WorkloadReport
{
    private const NODE_WORKERS = [
        'discord.js', 'eris', 'oceanic.js', 'telegraf', 'node-telegram-bot-api', 'grammy', 'whatsapp-web.js',
        'bullmq', 'bull', 'bee-queue', 'agenda', 'amqplib', 'kafkajs', 'node-cron', 'cron',
    ];

    private const NODE_WEB = [
        'express', 'fastify', 'koa', '@hapi/hapi', 'hapi', 'restify', 'polka', 'hono', 'h3', 'next', 'nuxt', '@nestjs/core',
        '@nestjs/platform-express', 'socket.io', 'vite', 'react-scripts', '@sveltejs/kit', 'astro', '@remix-run/node',
    ];

    private const PYTHON_WORKERS = [
        'celery', 'rq', 'dramatiq', 'huey', 'arq', 'faust-streaming', 'discord.py', 'py-cord', 'nextcord', 'disnake',
        'python-telegram-bot', 'aiogram', 'pyrogram', 'telethon', 'apscheduler', 'schedule',
    ];

    private const PYTHON_WEB = [
        'django', 'flask', 'fastapi', 'starlette', 'gunicorn', 'uvicorn', 'tornado', 'sanic', 'bottle', 'falcon',
        'quart', 'streamlit', 'chainlit', 'gradio', 'litestar', 'pyramid',
    ];

    private const RUBY_WORKERS = ['sidekiq', 'resque', 'delayed_job', 'shoryuken', 'sneakers', 'discordrb', 'telegram-bot-ruby'];

    private const RUBY_WEB = ['rails', 'sinatra', 'puma', 'hanami', 'roda', 'unicorn', 'thin', 'falcon', 'rack'];

    /**
     * `declared` is what the app config says, `suggested` is `worker` when the project looks like one and declares
     * nothing, and `libraries` are what it was judged by.
     *
     * @param  array{primary: ?int, compose: list<int>, dockerfile_expose: ?int}  $ports  {@see PortsReport::of()}
     * @return array{declared: ?string, suggested: ?string, libraries: list<string>, reason: ?string}
     */
    public static function of(ProjectContext $context, ?AppConfig $appConfig, array $ports): array
    {
        $declared = $appConfig?->workload()?->workload;
        $libraries = self::workerLibraries($context);
        $suggested = $declared === null && $libraries !== [] && ! self::namesAPort($appConfig, $ports) && ! self::servesWeb($context);

        return [
            'declared' => $declared,
            'suggested' => $suggested ? Workload::WORKER : null,
            'libraries' => $libraries,
            'reason' => $suggested
                ? 'It depends on '.implode(', ', $libraries).', has no web framework and names no port: it looks like a '
                    .'long-running process with nothing to route. Deploy it with workload: worker (build.workload on create, '
                    .'or the project\'s workload setting) so it is judged by its process staying up instead of an HTTP answer.'
                : null,
        ];
    }

    /** @return list<string> */
    private static function workerLibraries(ProjectContext $context): array
    {
        return [
            ...array_values(array_filter(self::NODE_WORKERS, $context->hasDep(...))),
            ...self::pythonOf($context, self::PYTHON_WORKERS),
            ...self::rubyOf($context, self::RUBY_WORKERS),
        ];
    }

    private static function servesWeb(ProjectContext $context): bool
    {
        return array_filter(self::NODE_WEB, $context->hasDep(...)) !== []
            || self::pythonOf($context, self::PYTHON_WEB) !== []
            || self::rubyOf($context, self::RUBY_WEB) !== [];
    }

    /** @param  array{primary: ?int, compose: list<int>, dockerfile_expose: ?int}  $ports */
    private static function namesAPort(?AppConfig $appConfig, array $ports): bool
    {
        $manifestPort = $appConfig?->manifest()['port'] ?? null;

        return $manifestPort !== null || $ports['compose'] !== [] || $ports['dockerfile_expose'] !== null;
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function pythonOf(ProjectContext $context, array $names): array
    {
        $manifests = implode("\n", PythonRuntime::manifestContents($context));

        return array_values(array_filter(
            $names,
            static fn (string $name): bool => preg_match('/(^|[\s"\'\[,])'.preg_quote($name, '/').'([\s<>=!~\[;,"\']|$)/mi', $manifests) === 1
        ));
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function rubyOf(ProjectContext $context, array $names): array
    {
        $gemfile = Gemfile::of($context);

        return array_values(array_filter($names, $gemfile->requires(...)));
    }
}
