<?php

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;

/**
 * Google Books answers a fixed number of queries a day to our key. Once it says they are over,
 * nobody asks again before the day turns.
 */
class GoogleBooksQuota
{
    private const OVER_KEY = 'google_books:over';

    // The day turns at midnight Pacific. A few minutes more, so that a late "over" from Google
    // right after midnight does not close the whole new day
    private const MINUTES_AFTER_MIDNIGHT = 10;

    public static function isOver(): bool
    {
        return Cache::has(self::OVER_KEY);
    }

    /**
     * Takes note of an answer that says the queries of the day are over. The limit per minute
     * comes with the same status and the same reason, so only the text tells them apart.
     *
     * @return bool Whether this was that answer
     */
    public static function closesWith(Response $response): bool
    {
        if (! in_array($response->status(), [403, 429]) || ! preg_match('/per ?day|dailyLimit/i', $response->body())) {
            return false;
        }

        Cache::put(self::OVER_KEY, true, self::renewsAt());

        return true;
    }

    public static function renewsAt(): CarbonInterface
    {
        return now('America/Los_Angeles')->subMinutes(self::MINUTES_AFTER_MIDNIGHT)
            ->addDay()->startOfDay()->addMinutes(self::MINUTES_AFTER_MIDNIGHT)
            ->setTimezone(config('app.timezone'));
    }
}
