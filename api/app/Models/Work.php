<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What the editions of a book have in common, in any language. Title, author and cover belong to the editions.
 */
class Work extends Model
{
    public function books(): HasMany
    {
        return $this->hasMany(Book::class);
    }
}
