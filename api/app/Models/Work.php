<?php

namespace App\Models;

use App\Services\BookMatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * What the editions of a book have in common, in any language. Title, author and cover belong to the editions.
 */
class Work extends Model
{
    public function books(): HasMany
    {
        return $this->hasMany(Book::class);
    }

    /**
     * The editions of a work, first the one shown for it: the printed one that most readers have, in Portuguese
     * when there is one; without readers, the latest Brazilian one that has a cover and an ASIN.
     *
     * @param  Collection<int, Book>  $editions  With readers_count, see Book::scopeWithReadersCount
     * @return Collection<int, Book>
     */
    public static function sortEditions(Collection $editions): Collection
    {
        $order = fn (Book $book) => [
            BookMatcher::isPortuguese($book->language) || BookMatcher::isBrazilian($book),
            filled($book->thumbnail),
            ! in_array($book->format, ['ebook', 'audiobook'], true),
            (int) $book->readers_count,
            BookMatcher::isBrazilian($book),
            filled($book->amazon_asin),
            (string) $book->published_date?->format('Y-m-d'),
            $book->id, // So that it is always the same one
        ];

        return $editions->sort(fn (Book $a, Book $b) => $order($b) <=> $order($a))->values();
    }
}
