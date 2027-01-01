<?php

namespace App\Services;

use App\Exceptions\GoogleBooksDailyLimitException;
use App\Services\Providers\GoogleBooksProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Finds the Brazilian edition of a book when a search only has the one from Portugal or abroad.
 *
 * Google knows the Brazilian "Duna" and "Torto Arado", but only answers with them when asked by
 * ISBN. Open Library lists the ISBNs of every edition, so it tells which ones to ask for.
 */
class BrazilianEditionFinder
{
    // Each one is a query of Google's daily quota
    private const MAX_ISBNS = 3;

    public function __construct(private GoogleBooksProvider $google, private AmazonEnrichmentService $amazon) {}

    /**
     * @param  bool  $import  Whether it is for an import, which may use fewer queries of Google's day
     * @return array|null A book as the search providers return it
     *
     * @throws GoogleBooksDailyLimitException When it can only be known tomorrow
     */
    public function find(string $title, ?string $author, bool $import = false): ?array
    {
        if (BookMatcher::normalize($author) === '') {
            return null;
        }

        // "Torto Arado (Prémio LeYa 2018)"
        $title = trim(preg_replace('/\s*\([^)]*\)/u', '', $title)) ?: $title;
        $key = 'brazilian_edition:'.md5(BookMatcher::normalize($title).'|'.BookMatcher::normalize($author));
        $known = Cache::get($key);

        if ($known !== null) {
            return $known ?: null;
        }

        // Without Google there is nobody to ask for the edition, so Open Library would be asked in vain
        if (GoogleBooksQuota::isOver($import)) {
            throw new GoogleBooksDailyLimitException;
        }

        try {
            $response = Http::timeout(5)->get('https://openlibrary.org/search.json', [
                'title' => $title, 'author' => $author, 'language' => 'por', 'fields' => 'author_name,isbn', 'limit' => 3,
            ])->throw();
        } catch (\Exception) {
            return null; // Only a preference: the edition already found will do
        }

        foreach ($this->brazilianIsbns($response->json('docs') ?? [], $author) as $isbn) {
            $result = $this->google->search($isbn, ['import' => $import]);

            if ($result['daily_limit'] ?? false) {
                throw new GoogleBooksDailyLimitException;
            }

            if ($result['retry'] ?? false) {
                return null;
            }

            foreach ($result['books'] as $book) {
                // Many of these records have no author; the title still has to be the same
                if (BookMatcher::best([['authors' => $book['authors'] ?: $author] + $book], $title, $author)) {
                    $book['authors'] = $book['authors'] ?: $author;

                    if ($asin = $this->amazon->resolveAsinFromIsbn($isbn)) {
                        $book['thumbnail'] = AmazonEnrichmentService::coverUrl($asin);
                    }

                    Cache::put($key, $book, now()->addDays(30));

                    return $book;
                }
            }
        }

        Cache::put($key, false, now()->addDays(30));

        return null;
    }

    private function brazilianIsbns(array $works, string $author): array
    {
        $isbns = collect($works)
            ->filter(fn (array $work) => BookMatcher::sameAuthor($author, implode(', ', $work['author_name'] ?? [])))
            ->flatMap(fn (array $work) => $work['isbn'] ?? [])
            ->map(BookMatcher::isbn13(...))
            ->filter(fn (?string $isbn) => $isbn && BookMatcher::isBrazilian(['isbn' => $isbn]));

        return $isbns->unique()->take(self::MAX_ISBNS)->values()->all();
    }
}
