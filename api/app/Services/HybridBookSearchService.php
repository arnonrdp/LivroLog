<?php

namespace App\Services;

use App\Exceptions\GoogleBooksDailyLimitException;
use App\Models\Book;
use App\Transformers\BookTransformer;
use Illuminate\Support\Arr;

class HybridBookSearchService
{
    private MultiSourceBookSearchService $multiSourceService;

    private AmazonLinkEnrichmentService $amazonEnrichmentService;

    private BookCompleter $completer;

    public function __construct(
        MultiSourceBookSearchService $multiSourceService,
        AmazonLinkEnrichmentService $amazonEnrichmentService,
        BookCompleter $completer
    ) {
        $this->multiSourceService = $multiSourceService;
        $this->amazonEnrichmentService = $amazonEnrichmentService;
        $this->completer = $completer;
    }

    /**
     * Search books using hybrid approach: local database first, then external APIs
     *
     * @param  string  $query  Search query
     * @param  array  $options  Search options
     * @return array Combined search results
     */
    public function search(string $query, array $options = []): array
    {
        $includes = $options['includes'] ?? [];
        $maxResults = $options['maxResults'] ?? 20;
        $transformer = new BookTransformer;

        // Step 1: Search local database
        $localResults = $this->searchLocalDatabase($query, $maxResults);
        $localBooks = $transformer->transform($localResults, [...$includes, 'language']);

        // Step 2: Search external APIs
        $externalResults = $this->multiSourceService->search($query, $options);
        $externalBooks = $externalResults['data'] ?? [];
        $localBooks = $this->fillGaps($localBooks, $externalBooks);

        // Step 3: Remove duplicates and put the book that was asked for first
        $combinedBooks = BookMatcher::rank($this->mergeAndDeduplicateResults($localBooks, $externalBooks), $query);

        if ($edition = $this->brazilianEdition($combinedBooks[0] ?? null, $query)) {
            $edition = $transformer->transform([$edition], [...$includes, 'language']);
            $combinedBooks = BookMatcher::rank($this->mergeAndDeduplicateResults($localBooks, [...$edition, ...$externalBooks]), $query);
        }

        // Step 4: Limit to requested maxResults (with minimum to show Amazon results)
        $effectiveLimit = max($maxResults, 30); // Ensure we show at least 30 results to display Amazon books
        $finalBooks = array_slice($combinedBooks, 0, $effectiveLimit);

        if (! in_array('details', $includes)) {
            $finalBooks = array_map(fn (array $book) => Arr::except($book, 'language'), $finalBooks);
        }

        // Step 5: Enrich with Amazon purchase links
        $finalBooks = $this->amazonEnrichmentService->enrichBooksWithAmazonLinks($finalBooks, $options);

        return $this->buildHybridResponse($finalBooks, $localResults, $externalResults, $query, $options);
    }

    /**
     * The Brazilian edition of the book that was asked for, when only the one from Portugal was found.
     * Someone who types "Dune" wants the original, so other languages stay as they are.
     */
    private function brazilianEdition(?array $first, string $query): ?array
    {
        if (! $first || ! BookMatcher::isPortuguese($first['language'] ?? null) || ! BookMatcher::isForeignEdition($first) || ! BookMatcher::answers($first, $query)) {
            return null;
        }

        try {
            return app(BrazilianEditionFinder::class)->find($first['title'], $first['authors'] ?? null);
        } catch (GoogleBooksDailyLimitException) {
            return null; // Whoever searches wants an answer now, in any edition
        }
    }

    /**
     * Search local database for books
     */
    private function searchLocalDatabase(string $query, int $limit): array
    {
        $searchQuery = Book::query();

        // Search in multiple fields
        $searchQuery->where(function ($q) use ($query) {
            $q->where('title', 'LIKE', "%{$query}%")
                ->orWhere('authors', 'LIKE', "%{$query}%")
                ->orWhere('isbn', 'LIKE', "%{$query}%")
                ->orWhere('publisher', 'LIKE', "%{$query}%")
                ->orWhere('google_id', 'LIKE', "%{$query}%")
              // Search in JSON industry_identifiers
                ->orWhereJsonContains('industry_identifiers', $query)
                ->orWhereIn('isbn', BookMatcher::isbnForms($query));

            // "Torto arado Itamar": each word in the title or in the author
            preg_match_all('/[\p{L}\p{N}]{3,}/u', $query, $words);
            if ($words[0]) {
                $q->orWhere(function ($all) use ($words) {
                    foreach ($words[0] as $word) {
                        $all->where(fn ($either) => $either->where('title', 'LIKE', "%{$word}%")->orWhere('authors', 'LIKE', "%{$word}%"));
                    }
                });
            }
        });

        // Order by relevance: exact title matches first, then others
        $searchQuery->orderByRaw('
            CASE 
                WHEN title = ? THEN 1
                WHEN title LIKE ? THEN 2
                WHEN authors LIKE ? THEN 3
                ELSE 4
            END
        ', [$query, "{$query}%", "%{$query}%"]);

        return $searchQuery->limit($limit * 2)->get()->toArray(); // Get more to allow for deduplication
    }

    /**
     * Books of ours without a cover or a synopsis take them, for good, from the same book found outside
     */
    private function fillGaps(array $localBooks, array $externalBooks): array
    {
        $incomplete = array_filter($localBooks, fn (array $book) => BookCompleter::isIncomplete($book));

        if (! $incomplete || ! $externalBooks) {
            return $localBooks;
        }

        $books = Book::findMany(array_column($incomplete, 'id'))->keyBy('id');

        foreach ($incomplete as $i => $local) {
            if ($book = $books[$local['id']] ?? null) {
                $this->completer->fill($book, $externalBooks);
                $book->save();
                $localBooks[$i] = [...$local, 'thumbnail' => $book->thumbnail, 'description' => $book->description];
            }
        }

        return $localBooks;
    }

    /**
     * Merge and deduplicate results from local and external sources
     */
    private function mergeAndDeduplicateResults(array $localBooks, array $externalBooks): array
    {
        $seen = [];
        $combinedBooks = [];

        // Local books first: they win over the same book from outside
        foreach (['local' => $localBooks, 'external' => $externalBooks] as $source => $books) {
            foreach ($books as $book) {
                $identifiers = $this->bookIdentifiers($book);

                if (! array_intersect($identifiers, $seen)) {
                    $combinedBooks[] = [...$book, 'source' => $source];
                }

                array_push($seen, ...$identifiers);
            }
        }

        return $combinedBooks;
    }

    /**
     * Google lists one edition several times, each with its own id, so any code in common is enough.
     * Only a book without codes is compared by title and author.
     */
    private function bookIdentifiers(array $book): array
    {
        $isbn = BookMatcher::isbn13($book['isbn'] ?? null);
        $identifiers = array_filter([
            ! empty($book['google_id']) ? 'google:'.$book['google_id'] : null,
            $isbn ? 'isbn:'.$isbn : null,
        ]);

        return $identifiers ?: ['title_author:'.BookMatcher::normalize($book['title'] ?? '').'|'.BookMatcher::normalize($book['authors'] ?? '')];
    }

    /**
     * Build final hybrid response
     */
    private function buildHybridResponse(
        array $finalBooks,
        array $localResults,
        array $externalResults,
        string $query,
        array $options
    ): array {
        $localCount = count($localResults);
        $externalCount = count($externalResults['data'] ?? []);
        $finalCount = count($finalBooks);

        $perPage = $options['maxResults'] ?? 20;

        return [
            'data' => $finalBooks,
            'meta' => [
                'current_page' => 1,
                'from' => $finalCount > 0 ? 1 : null,
                'last_page' => 1,
                'per_page' => $perPage,
                'to' => $finalCount,
                'total' => $finalCount,
            ],
            'search_info' => [
                'provider' => 'Hybrid Search',
                'original_query' => $query,
                'search_strategy' => 'local_first_then_external',
                'local_results_found' => $localCount,
                'external_results_found' => $externalCount,
                'total_before_dedup' => $localCount + $externalCount,
                'final_results' => $finalCount,
                'external_provider_used' => $externalResults['search_info']['provider'] ?? 'None',
                'cached_at' => now()->toISOString(),
            ],
        ];
    }
}
