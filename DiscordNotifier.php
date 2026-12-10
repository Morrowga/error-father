<?php

namespace App\Support;

use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends errors of a Laravel project to a Discord channel. Reusable in any Laravel 11+ project.
 *
 * Install:
 *   1. Place this file at app/Support/DiscordNotifier.php and discord-notifier.php at config/discord-notifier.php.
 *   2. AppServiceProvider::boot():  \App\Support\DiscordNotifier::register();
 *   3. .env:
 *        DISCORD_ERROR_WEBHOOK=https://discord.com/api/webhooks/...
 *        DISCORD_PROJECT_NAME=my-project
 *        DISCORD_ENVIRONMENT=production      # or staging
 *        DISCORD_DEVELOPER_IDS=111,222       # Discord user ids to mention on errors (optional)
 *      then: php artisan config:clear && php artisan queue:restart
 *   4. Test:  php artisan tinker --execute="Log::error('Discord test');"
 *
 * Sent: failed scheduled tasks (background ones too), failed queue jobs, everything logged as
 * error or higher (includes unhandled exceptions), and one "alive" message a day.
 * Not detected: a stopped server or scheduler - then the daily message is missing.
 *
 * Personal data is removed before sending (SQL values, e-mail addresses, long numbers, tokens);
 * the full detail stays in the project's own log. This class never throws and never logs.
 */
class DiscordNotifier
{
    /** The same error is sent once in this period. */
    private const REPEAT_AFTER_SECONDS = 600;

    /** Upper limit when many different errors happen at once. */
    private const MAX_PER_MINUTE = 20;

    private const ERROR_LEVELS = ['error', 'critical', 'alert', 'emergency'];

    /** @var array<string, int> used when the cache itself is broken (e.g. database down) */
    private static array $sentWithoutCache = [];

    public static function register(): void
    {
        Event::listen(MessageLogged::class, fn (MessageLogged $e) => self::onLog($e));

        Event::listen(ScheduledTaskFailed::class, fn (ScheduledTaskFailed $e) => self::guard(
            fn () => self::error('Scheduled task failed', $e->exception, self::taskName($e->task))
        ));

        // A background command's own output is thrown away; only the exit code tells that it failed.
        Event::listen(ScheduledBackgroundTaskFinished::class, fn (ScheduledBackgroundTaskFinished $e) => self::guard(function () use ($e) {
            if ((int) $e->task->exitCode !== 0) {
                $task = self::taskName($e->task);
                self::send('Scheduled task failed', "Exit code {$e->task->exitCode}. See the project log.", $task, null, 'schedule|'.$task);
            }
        }));

        Event::listen(JobFailed::class, fn (JobFailed $e) => self::guard(
            fn () => self::error('Queue job failed', $e->exception, $e->job->resolveName())
        ));

        self::scheduleAliveMessage();
    }

    private static function onLog(MessageLogged $event): void
    {
        self::guard(function () use ($event) {
            if (! in_array($event->level, self::ERROR_LEVELS, true)) {
                return;
            }

            $exception = $event->context['exception'] ?? null;

            if ($exception instanceof Throwable) {
                self::error('Error', $exception);

                return;
            }

            $detail = $event->context['error'] ?? null;
            $reason = (string) $event->message.(is_string($detail) ? ': '.$detail : '');

            self::send('Error', $reason);
        });
    }

    private static function error(string $title, Throwable $e, ?string $task = null): void
    {
        // The same exception reaches us twice (task / job event, then the log): same key, sent once.
        self::send($title, $e->getMessage() ?: get_class($e), $task, self::location($e), get_class($e).'|'.$e->getMessage());
    }

    private static function send(string $title, string $reason, ?string $task = null, ?string $where = null, ?string $key = null): void
    {
        if (blank(config('discord-notifier.webhook'))) {
            return;
        }

        $reason = self::clean($reason);

        // Numbers are ignored in the key, so "failed for id 1", "... id 2" count as one error.
        if (! self::firstTime(preg_replace('/\d+/', '#', $key ?? $title.'|'.$reason))) {
            return;
        }

        $environment = strtoupper((string) config('discord-notifier.environment'));
        $icon = $environment === 'PRODUCTION' ? '🔴' : '🟡';

        $developers = self::developerIds();

        $lines = array_filter([
            implode(' ', array_map(fn (string $id) => "<@{$id}>", $developers)),
            "{$icon} **[".config('discord-notifier.project')." / {$environment}] {$title}**",
            $task ? "Task: {$task}" : null,
            "Reason: {$reason}",
            $where ? "Where: {$where}" : null,
            'Source: '.self::source(),
            'Time: '.now('Asia/Tokyo')->format('Y-m-d H:i:s').' JST',
        ]);

        self::post(implode("\n", $lines), $developers);
    }

    /** @return string[] Discord user ids from the settings */
    private static function developerIds(): array
    {
        preg_match_all('/\d{5,}/', (string) config('discord-notifier.developers'), $matches);

        return array_slice(array_values(array_unique($matches[0])), 0, 20);
    }

    /** @param  string[]  $mention  the only users this message may ping */
    private static function post(string $content, array $mention = []): void
    {
        Http::connectTimeout(2)->timeout(3)->post(config('discord-notifier.webhook'), [
            'content' => mb_substr($content, 0, 1900),
            // an error text can never ping @everyone or anyone else
            'allowed_mentions' => ['parse' => [], 'users' => $mention],
        ]);
    }

    private static function clean(string $text): string
    {
        // Laravel appends the whole statement with its values to database errors
        $text = preg_replace('/\s*\((Connection|SQL): .*$/s', '', $text);

        $text = preg_replace(
            [
                "/Duplicate entry '.*?' for key/s",
                "/(Incorrect [a-z ]+ value): '.*?'/is",
                '/[\w.+\-]+@[\w\-]+(\.[\w\-]+)+/u',
                '/(https?:\/\/[^\s?"\']+)\?[^\s"\']*/',
                '/\b(?=[A-Za-z0-9_\-:.]*\d)(?=[A-Za-z0-9_\-:.]*[A-Z])[A-Za-z0-9_\-:.]{32,}/',
                '/(?<!\d)\+?\d[\d\-]{8,}\d(?!\d)/',
            ],
            [
                "Duplicate entry '?' for key",
                "$1: '?'",
                '[email]',
                '$1?[removed]',
                '[token]',
                '[number]',
            ],
            $text
        );

        return mb_substr(trim((string) $text), 0, 600);
    }

    /** First line of the project's own code on the way to the error. */
    private static function location(Throwable $e): string
    {
        $frames = array_merge([['file' => $e->getFile(), 'line' => $e->getLine()]], $e->getTrace());

        foreach ($frames as $frame) {
            if (isset($frame['file']) && str_starts_with($frame['file'], app_path())) {
                return self::relative($frame['file']).':'.($frame['line'] ?? '?');
            }
        }

        return self::relative($e->getFile()).':'.$e->getLine();
    }

    private static function relative(string $path): string
    {
        return ltrim(str_replace(base_path(), '', $path), DIRECTORY_SEPARATOR);
    }

    private static function source(): string
    {
        if (app()->runningInConsole()) {
            return 'artisan '.($_SERVER['argv'][1] ?? '');
        }

        return self::clean(request()->method().' /'.ltrim(request()->path(), '/'));
    }

    private static function taskName($task): string
    {
        if ($task->description) {
            return $task->description;
        }

        return trim((string) preg_replace("/^.*?artisan'?\s*/", '', (string) $task->command)) ?: $task->getSummaryForDisplay();
    }

    private static function firstTime(string $key): bool
    {
        $key = 'discord-notifier:'.md5($key);
        $minute = 'discord-notifier:minute:'.now()->format('YmdHi');

        try {
            if (! Cache::add($key, 1, self::REPEAT_AFTER_SECONDS)) {
                return false;
            }

            Cache::add($minute, 0, 120);

            return Cache::increment($minute) <= self::MAX_PER_MINUTE;
        } catch (Throwable) {
            if (time() - (self::$sentWithoutCache[$key] ?? 0) < self::REPEAT_AFTER_SECONDS) {
                return false;
            }

            self::$sentWithoutCache[$key] = time();

            return true;
        }
    }

    private static function scheduleAliveMessage(): void
    {
        $add = function (Schedule $schedule) {
            $at = config('discord-notifier.alive_at');

            if (blank(config('discord-notifier.webhook')) || blank($at)) {
                return;
            }

            $schedule->call(fn () => self::guard(function () {
                $environment = strtoupper((string) config('discord-notifier.environment'));
                self::post('🟢 ['.config('discord-notifier.project')." / {$environment}] scheduler is running - ".now('Asia/Tokyo')->format('Y-m-d H:i').' JST');
            }))->name('discord-notifier:alive')->dailyAt($at)->timezone('Asia/Tokyo');
        };

        app()->resolved(Schedule::class) ? $add(app(Schedule::class)) : app()->afterResolving(Schedule::class, $add);
    }

    /** A broken notification must never break the application. */
    private static function guard(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable) {
            // not logged on purpose: logging here would call this class again
        }
    }
}
