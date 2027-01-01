<?php

namespace App\Services;

use App\Models\Book;
use App\Services\Providers\GoogleBooksProvider;
use Illuminate\Support\Arr;

/**
 * Gives a book of the catalogue the cover, the synopsis, the publisher and the year it lacks. Never changes what it has.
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

        // Only a record with the same ISBN will do, so without one there is nothing to ask for
        if (self::isIncomplete($book) && $isbn = BookMatcher::isbn13($book->isbn)) {
            $result = $this->google->search($isbn, ['import' => $import]);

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
        foreach ($found as $other) {
            $edition = BookMatcher::sameIsbn($book, $other) && BookMatcher::plausible($other, (string) $book->title, $book->authors)
                ? array_filter(['publisher' => mb_substr((string) ($other['publisher'] ?? ''), 0, 255), 'published_date' => Book::publishedDate($other['published_date'] ?? null)])
                : [];

            foreach ([...self::takeable($book, $other), ...$edition] as $field => $value) {
                if (blank($book->$field)) {
                    $book->$field = $value;
                }
            }
        }
    }

    /**
     * The cover and the synopsis that a book may take from a record found outside. Another ISBN is another
     * edition, with its own cover, and maybe an adaptation: the same title and author are not enough.
     *
     * @return array<string, string>
     */
    public static function takeable(mixed $book, array $found): array
    {
        if (! BookMatcher::sameIsbn($book, $found) || ! BookMatcher::plausible($found, (string) $book['title'], $book['authors'] ?? null)) {
            return [];
        }

        $fields = array_filter(Arr::only($found, self::FIELDS), filled(...));

        return BookMatcher::isInLanguage($fields['description'] ?? null, $book['language'] ?? null, $found['language'] ?? null)
            ? $fields
            : Arr::except($fields, 'description');
    }

    /**
     * What may not be taken, for who fills several fields at once
     *
     * @return string[]
     */
    public static function forbidden(mixed $book, array $found): array
    {
        return array_values(array_diff(self::FIELDS, array_keys(self::takeable($book, $found))));
    }

    public static function isIncomplete(mixed $book): bool
    {
        return blank($book['description'] ?? null) || blank($book['thumbnail'] ?? null);
    }
}
