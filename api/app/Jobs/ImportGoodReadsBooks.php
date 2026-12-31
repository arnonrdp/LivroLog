<?php

namespace App\Jobs;

use App\Models\GoodReadsImport;
use App\Services\GoodReadsImportService;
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

    public function __construct(public GoodReadsImport $import) {}

    /**
     * Execute the job.
     */
    public function handle(GoodReadsImportService $importer): void
    {
        $deadline = now()->addSeconds(self::SECONDS_TO_START_ROWS);

        foreach (array_slice($this->import->rows ?? [], $this->import->processed, self::BATCH_SIZE) as $row) {
            $this->countRow($importer->importRow($this->import->user, $row));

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
        Log::error("GoodReads import {$this->import->id} gave up on row {$this->import->processed}: {$exception->getMessage()}");

        $this->countRow(GoodReadsImportService::FAILED);
        $this->continueOrFinish();
    }

    private function countRow(string $result): void
    {
        $this->import->increment($result, 1, ['processed' => $this->import->processed + 1]);
    }

    private function continueOrFinish(): void
    {
        if ($this->import->processed < $this->import->total) {
            self::dispatch($this->import);

            return;
        }

        $this->import->update(['rows' => null]);
    }
}
