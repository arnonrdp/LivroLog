<?php

namespace App\Services;

use App\Models\Book;
use App\Services\Providers\GoogleBooksProvider;

/**
 * Gives a book of the catalogue the cover and the synopsis it lacks. Never changes what it has.
 */
class BookCompleter
{
    private const FIELDS = ['description', 'thumbnail'];

    public function __construct(private GoogleBooksProvider $google, private AmazonEnrichmentService $amazon) {}

    /**
     * Ask for what is missing, once per book: after Google answers, enriched_at says so
     *
     * @param  bool  $import  Whether it is for an import, which may use fewer queries of Google's day
     */
    public function complete(Book $book, bool $import = false): void
    {
        if ($book->enriched_at || ! self::isIncomplete($book)) {
            return;
        }

        if (blank($book->thumbnail) && $asin = $this->amazon->resolveAsinFromIsbn($book->isbn)) {
            $book->thumbnail = AmazonEnrichmentService::coverUrl($asin);
        }

        if (self::isIncomplete($book)) {
            // By title: Google's record of a printed book is mostly bare, and the synopsis is in the e-book's
            $author = trim(explode(',', (string) $book->authors)[0]);
            $result = $this->google->search(trim("{$book->title} {$author}"), ['title' => $book->title, 'author' => $author, 'import' => $import]);

            $this->fill($book, $result['books']);
            $book->enriched_at = ($result['retry'] ?? false) ? null : now();
        }

        $book->save();
    }

    /**
     * Fill the gaps with what a search has already brought. Does not save.
     */
    public function fill(Book $book, array $found): void
    {
        $language = fn (mixed $book) => substr(strtolower(BookMatcher::languageCode($book['language'] ?? null) ?? ''), 0, 2);

        foreach (self::FIELDS as $field) {
            if (filled($book->$field)) {
                continue;
            }

            // A synopsis in another language is no use
            $candidates = array_filter($found, fn (array $other) => filled($other[$field] ?? null)
                && (! $language($other) || ! $language($book) || $language($other) === $language($book)));

            $book->$field = BookMatcher::best($candidates, $book->title, $book->authors, $book->isbn)[$field] ?? null;
        }
    }

    public static function isIncomplete(mixed $book): bool
    {
        return blank($book['description'] ?? null) || blank($book['thumbnail'] ?? null);
    }
}
