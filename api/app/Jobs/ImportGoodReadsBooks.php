<?php

namespace App\Jobs;

use App\Models\Activity;
use App\Models\GoodReadsImport;
use App\Services\GoodReadsImportService;
use App\Services\GoogleBooksQuota;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Imports a few rows and queues itself again until the file is done.
 *
 * One job per import at a time, so a big library waits in line with everyone else's jobs
 * instead of filling the queue. Progress is saved row by row: a job killed by the worker's
 * 60s timeout resumes where it stopped.
 */
class ImportGoodReadsBooks implements ShouldQueue
{
    use Queueable;

    public const BATCH_SIZE = 20;

    // A new book costs about 2s (Amazon allows one search per second) and a slow answer up to
    // 30s, so no row starts later than this
    private const SECONDS_TO_START_ROWS = 20;

    public int $tries = 3;

    public bool $deleteWhenMissingModels = true;

    // Minutes to wait before each new round over the rows that were postponed
    private const RETRY_AFTER = [2, 10];

    // How long an import may wait for the daily limit of Google Books. After that, what is still
    // missing goes in with the data of the file, or to the reader's list, like in any last try
    private const MAX_DAYS = 7;

    /**
     * @param  int  $round  0 reads the file; the others go over the postponed rows
     * @param  int|null  $left  Postponed rows still to try in this round
     */
    public function __construct(public GoodReadsImport $import, public int $round = 0, public ?int $left = null) {}

    /**
     * Execute the job.
     */
    public function handle(GoodReadsImportService $importer): void
    {
        $deadline = now()->addSeconds(self::SECONDS_TO_START_ROWS);
        $lastTry = $this->round >= count(self::RETRY_AFTER);
        $waitsForQuota = $this->import->created_at->gt(now()->subDays(self::MAX_DAYS));

        foreach ($this->nextRows() as $index) {
            // One activity at the end, not one per book and per review
            $result = Activity::muted(fn () => $importer->importRow($this->import->user, $this->import->rows[$index], $lastTry, $waitsForQuota));
            $this->record($index, $result);

            if (now()->gte($deadline)) {
                break;
            }
        }

        $this->continueOrFinish();
    }

    /**
     * The same row timed out on every attempt: count it as failed and go on with the others.
     */
    public function failed(\Throwable $exception): void
    {
        $index = $this->nextRows()[0] ?? null;

        if ($index === null) {
            return;
        }

        Log::error("GoodReads import {$this->import->id} gave up on row {$index}: {$exception->getMessage()}");

        $this->record($index, GoodReadsImportService::FAILED);
        $this->continueOrFinish();
    }

    /**
     * Positions in the file. Every row before the cursor is either counted or postponed.
     */
    private function nextRows(): array
    {
        $postponed = $this->import->postponed ?? [];

        if ($this->round > 0) {
            return array_slice($postponed, 0, min(self::BATCH_SIZE, $this->left));
        }

        $cursor = $this->import->processed + count($postponed);

        return $cursor < $this->import->total ? range($cursor, min($cursor + self::BATCH_SIZE, $this->import->total) - 1) : [];
    }

    private function record(int $index, string $result): void
    {
        // Back to the end of the line, so one bad row does not hold the others
        $postponed = array_values(array_diff($this->import->postponed ?? [], [$index]));
        $this->left = $this->left === null ? null : $this->left - 1;

        if ($result === GoodReadsImportService::OUT_OF_QUOTA) {
            $this->import->resumes_at = GoogleBooksQuota::renewsAt();
        }

        if (in_array($result, [GoodReadsImportService::POSTPONED, GoodReadsImportService::OUT_OF_QUOTA], true)) {
            $this->import->postponed = [...$postponed, $index];
            $this->import->save();

            return;
        }

        if ($result === GoodReadsImportService::FAILED) {
            $row = $this->import->rows[$index];
            $title = trim($row['Pasted'] ?? $row['Title'] ?? '');
            // Without a title, the line in the file (the first one is the header)
            $this->import->failed_titles = [...$this->import->failed_titles ?? [], $title !== '' ? $title : '#'.($index + 2)];
        }

        if ($result === GoodReadsImportService::ANOTHER_EDITION) {
            $this->import->other_editions = [...$this->import->other_editions ?? [], trim($this->import->rows[$index]['Title'])];
            $result = GoodReadsImportService::IMPORTED;
        }

        $this->import->postponed = $postponed ?: null;
        $this->import->processed++;
        $this->import->{$result}++;
        $this->import->save();
    }

    private function continueOrFinish(): void
    {
        $waiting = count($this->import->postponed ?? []);

        if ($this->import->processed + $waiting < $this->import->total) {
            self::dispatch($this->import);
        } elseif ($waiting === 0) {
            $this->finish();
        } elseif ($this->left > 0) {
            self::dispatch($this->import, $this->round, $this->left);
        } elseif ($this->import->resumes_at?->isFuture()) {
            // Waiting for the day to turn is not a try: the round is the same when it comes back
            self::dispatch($this->import, max(1, $this->round), $waiting)->delay($this->import->resumes_at);
        } else {
            self::dispatch($this->import, $this->round + 1, $waiting)
                ->delay(now()->addMinutes(self::RETRY_AFTER[$this->round] ?? 10));
        }
    }

    private function finish(): void
    {
        // Already finished, by an attempt that was killed before the queue heard of it
        if ($this->import->rows === null) {
            return;
        }

        $this->import->update(['rows' => null]);

        if ($this->import->imported > 0) {
            Activity::create([
                'user_id' => $this->import->user_id,
                'type' => 'books_imported',
                'subject_type' => 'User',
                'subject_id' => $this->import->user_id,
                'metadata' => ['count' => $this->import->imported],
            ]);
        }
    }
}
