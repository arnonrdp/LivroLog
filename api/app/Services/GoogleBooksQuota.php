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
    // Of the 1,000 queries a day, imports leave the rest to who is searching for a book
    public const IMPORT_LIMIT = 800;

    private const OVER_KEY = 'google_books:over';

    // The day turns at midnight Pacific. A few minutes more, so that a late "over" from Google
    // right after midnight does not close the whole new day
    private const MINUTES_AFTER_MIDNIGHT = 10;

    /**
     * @param  bool  $import  Whether who asks is an import, which has to stop earlier
     */
    public static function isOver(bool $import = false): bool
    {
        return Cache::has(self::OVER_KEY) || ($import && self::used() >= self::IMPORT_LIMIT);
    }

    /**
     * Queries of today, from imports and from everyone else
     */
    public static function used(): int
    {
        return (int) Cache::get(self::usedKey());
    }

    /**
     * To be called before each query with our key
     */
    public static function count(): void
    {
        Cache::add(self::usedKey(), 0, self::renewsAt());
        Cache::increment(self::usedKey());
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

    private static function usedKey(): string
    {
        return 'google_books:used:'.self::renewsAt()->format('Y-m-d');
    }
}
