<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @OA\Schema(
 *     schema="GoodReadsImport",
 *     type="object",
 *     title="GoodReadsImport",
 *     description="Progress of a GoodReads CSV import",
 *
 *     @OA\Property(property="id", type="integer", example=1),
 *     @OA\Property(property="total", type="integer", example=300, description="Rows in the file"),
 *     @OA\Property(property="processed", type="integer", example=120),
 *     @OA\Property(property="imported", type="integer", example=110),
 *     @OA\Property(property="skipped", type="integer", example=6, description="Already on the shelf"),
 *     @OA\Property(property="failed", type="integer", example=4),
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
    ];

    protected $attributes = [
        'processed' => 0,
        'imported' => 0,
        'skipped' => 0,
        'failed' => 0,
    ];

    protected $casts = [
        'rows' => 'array',
    ];

    protected $visible = ['id', 'total', 'processed', 'imported', 'skipped', 'failed', 'active'];

    protected $appends = ['active'];

    /**
     * Get the user that owns this import.
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * An import with no progress for an hour is dead; it must not block the reader from trying again.
     */
    public function getActiveAttribute(): bool
    {
        return $this->processed < $this->total && $this->updated_at->gt(now()->subHour());
    }
}
