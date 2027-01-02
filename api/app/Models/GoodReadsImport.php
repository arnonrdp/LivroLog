<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @OA\Schema(
 *     schema="GoodReadsImport",
 *     type="object",
 *     title="GoodReadsImport",
 *     description="Progress of the import of a GoodReads CSV or of a pasted list",
 *
 *     @OA\Property(property="id", type="integer", example=1),
 *     @OA\Property(property="total", type="integer", example=300, description="Rows in the file"),
 *     @OA\Property(property="processed", type="integer", example=120),
 *     @OA\Property(property="imported", type="integer", example=110),
 *     @OA\Property(property="skipped", type="integer", example=6, description="Already on the shelf"),
 *     @OA\Property(property="failed", type="integer", example=4),
 *     @OA\Property(property="failed_titles", type="array", nullable=true, @OA\Items(type="string"), description="Titles that were not imported, or lines of a pasted list left for the reader to choose the book"),
 *     @OA\Property(property="other_editions", type="array", nullable=true, @OA\Items(type="string"), description="Titles that were imported although another edition of the work was on the shelf"),
 *     @OA\Property(property="waiting", type="integer", example=2, description="Books to look for again, because a book API did not answer"),
 *     @OA\Property(property="paused", type="boolean", example=false, description="Whether the waiting books depend on tomorrow's queries to Google Books. Another import may be started meanwhile"),
 *     @OA\Property(property="reading_status", type="string", nullable=true, example="read", description="Chosen for a pasted list; null for a file"),
 *     @OA\Property(property="active", type="boolean", example=true, description="Whether it is still running")
 * )
 */
class GoodReadsImport extends Model
{
    protected $table = 'goodreads_imports';

    protected $fillable = [
        'user_id',
        'rows',
        'total',
        'reading_status',
    ];

    protected $attributes = [
        'processed' => 0,
        'imported' => 0,
        'skipped' => 0,
        'failed' => 0,
    ];

    protected $casts = [
        'rows' => 'array',
        'postponed' => 'array',
        'failed_titles' => 'array',
        'other_editions' => 'array',
        'resumes_at' => 'datetime',
    ];

    protected $visible = ['id', 'total', 'processed', 'imported', 'skipped', 'failed', 'failed_titles', 'other_editions', 'waiting', 'paused', 'active', 'reading_status'];

    protected $appends = ['active', 'waiting', 'paused'];

    /**
     * Get the user that owns this import.
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function getWaitingAttribute(): int
    {
        return count($this->postponed ?? []);
    }

    /**
     * Every row was read, and the ones that are left wait for the daily limit of Google Books to renew
     */
    public function getPausedAttribute(): bool
    {
        return $this->waiting > 0 && $this->processed + $this->waiting >= $this->total && (bool) $this->resumes_at?->isFuture();
    }

    /**
     * An import with no progress for an hour is dead; it must not block the reader from trying again.
     */
    public function getActiveAttribute(): bool
    {
        return $this->processed < $this->total && max($this->updated_at, $this->resumes_at)->gt(now()->subHour());
    }
}
