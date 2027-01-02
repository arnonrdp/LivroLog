<?php

use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\OptionalAuth;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\SocialMediaCrawlerMiddleware;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: '', // Remove /api prefix since we're using api.domain.com subdomain
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'admin' => AdminMiddleware::class,
            'auth.optional' => OptionalAuth::class,
            'social.crawler' => SocialMediaCrawlerMiddleware::class,
        ]);

        // Add security headers to all requests
        $middleware->append(SecurityHeaders::class);

        // To all of them, so that it also sees what the authentication refuses
        $middleware->append(SetLocale::class);

        // Add social media crawler middleware to web routes
        $middleware->web(append: [
            SocialMediaCrawlerMiddleware::class,
        ]);
    })
    ->withSchedule(function (Schedule $schedule): void {
        // Database backups run from the VPS host's cron (deploy/backup.cron), not here

        // Catch books that still lack an ASIN (no ISBN at creation, CDN hiccup, ISBN added later)
        $schedule->command('books:backfill-asins')->dailyAt('04:00')->withoutOverlapping(60);

        // Both do nothing unless turned on in the configuration. 13:00 UTC is 10:00 in Brasília
        $schedule->command('emails:shelf-reminder')->dailyAt('13:00');
        $schedule->command('emails:monthly-digest')->monthlyOn(1, '13:00');

        // Run queue worker every minute to process jobs. 10 jobs of at most 60s each, so a lock older than 10
        // minutes belongs to a worker that was killed. The default, 24h, would stop the queue for a day
        $schedule->command('queue:work --tries=3 --timeout=60 --sleep=3 --max-jobs=10 --stop-when-empty')
            ->everyMinute()
            ->withoutOverlapping(10)
            ->runInBackground();
    })
    ->withExceptions(function (): void {
        //
    })->create();
