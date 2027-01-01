<?php

namespace App\Services;

use App\Models\Book;

/**
 * Finds the work of a book among those of the catalogue. In doubt there is none: two works that are one
 * can be joined later, but a wrong one would mix the ratings and the reviews of two books.
 */
class WorkFinder
{
    public function find(Book $book): ?int
    {
        // The database only narrows it down by one word of the title, without its subtitle
        $main = explode(' ', BookMatcher::mainTitle((string) $book->title));
        preg_match_all('/[\p{L}\p{N}]+/u', (string) $book->title, $words);
        $word = collect($words[0])->filter(fn (string $word) => in_array(BookMatcher::normalize($word), $main, true))
            ->sortByDesc(fn (string $word) => mb_strlen($word))->first();

        if ($word === null || blank($book->authors)) {
            return null;
        }

        return BookMatcher::workOf($book, Book::where('title', 'like', "%{$word}%")->whereNotNull('work_id')->where('id', '!=', (string) $book->id)
            ->get(['id', 'title', 'subtitle', 'authors', 'categories', 'isbn', 'work_id']));
    }
}
