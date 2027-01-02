<?php

namespace App\Services;

use App\Exceptions\GoogleBooksDailyLimitException;
use App\Models\Book;
use App\Models\Work;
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
        $localBooks = $transformer->transform($localResults, [...$includes, ...BookTransformer::INTERNAL_FIELDS]);

        // Step 2: Search external APIs
        $externalResults = $this->multiSourceService->search($query, $options);
        $externalBooks = $externalResults['data'] ?? [];
        $localBooks = $this->fillGaps($localBooks, $externalBooks);

        // Step 3: Remove duplicates and put the book that was asked for first
        $combinedBooks = BookMatcher::rank($this->mergeAndDeduplicateResults($localBooks, $externalBooks), $query);

        if ($edition = $this->brazilianEdition($combinedBooks[0] ?? null, $query)) {
            $edition = $transformer->transform([$edition], [...$includes, ...BookTransformer::INTERNAL_FIELDS]);
            $combinedBooks = BookMatcher::rank($this->mergeAndDeduplicateResults($localBooks, [...$edition, ...$externalBooks]), $query);
        }

        // Step 4: Limit to requested maxResults (with minimum to show Amazon results)
        $effectiveLimit = max($maxResults, 30); // Ensure we show at least 30 results to display Amazon books
        $finalBooks = array_slice($this->groupByWork($combinedBooks, $query, $includes), 0, $effectiveLimit);

        if (! in_array('details', $includes)) {
            // One that only the APIs know is shown among its editions, and nobody can ask for its details later. The subtitle
            // stays in all: it is what tells "Dom Casmurro" from its version in comics
            $hidden = array_diff(BookTransformer::INTERNAL_FIELDS, ['subtitle']);
            $finalBooks = array_map(fn (array $book) => empty($book['id']) ? $book : Arr::except($book, $hidden), $finalBooks);
        }

        // Step 5: Enrich with Amazon purchase links
        $finalBooks = $this->amazonEnrichmentService->enrichBooksWithAmazonLinks($finalBooks, $options);

        return $this->buildHybridResponse($finalBooks, $localResults, $externalResults, $query, $options);
    }

    /**
     * One row for each work, in the place of its best edition and with the cover that stands for it. The ones
     * that only the APIs know go along in other_editions, since there is no id to ask for them later.
     */
    private function groupByWork(array $books, string $query, array $includes): array
    {
        $works = array_filter(array_column($books, 'work_id'));
        $editions = Book::whereIn('work_id', $works)->withReadersCount()->get();
        $known = $editions->all();
        $groups = [];

        foreach ($books as $i => $book) {
            if (empty($book['work_id'])) {
                $book['work_id'] = BookMatcher::workOf($book, $known) ?? "new-$i";
                $known[] = $book;
            }

            $groups[$book['work_id']][] = $book;
        }

        $editions = $editions->groupBy('work_id')->map(Work::sortEditions(...));
        $exact = BookMatcher::isbn13($query) !== null; // An ISBN asks for one edition, not for the book

        return array_values(array_map(function (array $found) use ($editions, $exact, $includes) {
            $best = $found[0];
            $ours = $editions->get($best['work_id'], collect());
            $shown = $best;

            // Nobody here has ours, which is from Portugal or a translation: who asks in Brazil has the Brazilian one
            $brazilian = $ours->isNotEmpty() && ! $ours[0]->readers_count && ! BookMatcher::isBrazilian($ours[0])
                ? collect($found)->first(fn (array $book) => empty($book['id']) && ! empty($book['thumbnail']) && BookMatcher::isBrazilian($book))
                : null;

            if ($brazilian && ! $exact) {
                $shown = $brazilian;
            } elseif (! $exact && $ours->isNotEmpty()) {
                $shown = collect($found)->firstWhere('id', $ours[0]->id)
                    ?? [...(new BookTransformer)->transform($ours[0]->toArray(), [...$includes, ...BookTransformer::INTERNAL_FIELDS]), 'source' => 'local'];
            }

            $others = array_values(array_filter($found, fn (array $book) => $book !== $shown && empty($book['id']) && ! empty($book['thumbnail']) && ! empty($book['isbn'])));

            return [
                ...$shown,
                'work_id' => is_int($shown['work_id']) ? $shown['work_id'] : null,
                'editions_count' => $ours->whereNotNull('thumbnail')->count() + count($others) + (empty($shown['id']) ? 1 : 0),
                'other_editions' => $others,
                // Who looked for "The Housemaid" and got "A empregada" should know why
                'found_title' => BookMatcher::mainTitle($best['title'] ?? '') === BookMatcher::mainTitle($shown['title'] ?? '') ? null : $best['title'],
            ];
        }, $groups));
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
                ->orWhereIn('id', BookMatcher::isbn13($query) ? Book::withIsbn($query)->pluck('id') : []);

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
        $incomplete = array_filter($localBooks, fn (array $book) => BookCompleter::isIncomplete($book) || blank($book['publisher'] ?? null) || blank($book['published_date'] ?? null));

        if (! $incomplete || ! $externalBooks) {
            return $localBooks;
        }

        $books = Book::findMany(array_column($incomplete, 'id'))->keyBy('id');

        foreach ($incomplete as $i => $local) {
            if ($book = $books[$local['id']] ?? null) {
                $this->completer->fill($book, $externalBooks);
                $book->save();
                $localBooks[$i] = [...$local, 'thumbnail' => $book->thumbnail, 'description' => $book->description, 'publisher' => $book->publisher, 'published_date' => $book->published_date?->toJSON()];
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
        $identifiers = [
            ...! empty($book['google_id']) ? ['google:'.$book['google_id']] : [],
            ...array_map(fn (string $isbn) => "isbn:$isbn", array_unique(BookMatcher::isbnsOf($book))),
        ];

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
