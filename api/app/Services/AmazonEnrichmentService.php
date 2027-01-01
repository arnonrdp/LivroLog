<?php

namespace App\Services;

use App\Models\Book;
use App\Services\Amazon\AmazonProviderFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AmazonEnrichmentService
{
    /**
     * Enrich book with Amazon data (admin version with scraper fallback)
     * Returns detailed result for admin UI feedback
     *
     * @param  bool  $forceRefresh  If true, will re-fetch even if book has ASIN
     */
    public function enrichBookWithAmazonAdmin(Book $book, bool $forceRefresh = false): array
    {
        try {
            // Skip if book already has ASIN and not forcing refresh
            if ($book->amazon_asin && ! $forceRefresh) {
                return [
                    'success' => true,
                    'message' => 'Book already has ASIN',
                    'source' => null,
                    'fields_filled' => [],
                ];
            }

            Log::info("Starting admin Amazon enrichment for book: {$book->title} (ID: {$book->id})", [
                'force_refresh' => $forceRefresh,
            ]);

            // Step 1: Try Amazon API first (Creators API or PA-API)
            $amazonData = $this->searchAmazonBook($book);
            $source = 'api';

            // If API returned data but no description, scrape it
            if ($amazonData && empty($amazonData['description']) && ! empty($amazonData['amazon_asin'])) {
                $scraper = app(AmazonScraperService::class);
                $description = $scraper->scrapeDescriptionByAsin($amazonData['amazon_asin']);
                if ($description) {
                    $amazonData['description'] = $description;
                }
            }

            // Step 2: If API failed, try web scraping
            if (! $amazonData) {
                Log::info("Amazon API failed for book {$book->id}, trying web scraper");
                $scraperService = app(AmazonScraperService::class);
                $amazonData = $scraperService->searchAndExtract($book);
                $source = 'scraper';
            }

            if ($amazonData) {
                $filledFields = $this->updateBookWithAmazonDataAdmin($book, $amazonData, $forceRefresh);
                Log::info("Successfully enriched book {$book->id} with Amazon data via {$source}");

                return [
                    'success' => true,
                    'message' => "Book enriched via {$source}",
                    'source' => $source,
                    'fields_filled' => $filledFields,
                ];
            }

            // Neither PA-API nor scraper found data
            $book->update([
                'asin_status' => 'completed',
                'asin_processed_at' => now(),
            ]);

            Log::warning("Could not find Amazon data for book {$book->id}: {$book->title}");

            return [
                'success' => false,
                'message' => 'Could not find Amazon data',
                'source' => null,
                'fields_filled' => [],
            ];

        } catch (\Exception $e) {
            $book->update([
                'asin_status' => 'failed',
                'asin_processed_at' => now(),
            ]);
            Log::error("Admin Amazon enrichment failed for book {$book->id}: {$e->getMessage()}");

            return [
                'success' => false,
                'message' => 'Error enriching with Amazon: '.$e->getMessage(),
                'source' => null,
                'fields_filled' => [],
            ];
        }
    }

    /**
     * Try to enrich book using Amazon API only (no scraper fallback)
     * Used by admin endpoint - if this fails, frontend will show URL input dialog
     */
    public function enrichBookWithPaApiOnly(Book $book): array
    {
        try {
            Log::info("Trying Amazon API only for book: {$book->title} (ID: {$book->id})");

            $amazonData = $this->searchAmazonBook($book);

            if ($amazonData) {
                // If API returned no description, scrape it from the product page
                if (empty($amazonData['description']) && ! empty($amazonData['amazon_asin'])) {
                    Log::info("enrichBookWithPaApiOnly: API returned no description, scraping product page for book {$book->id}");
                    $scraper = app(AmazonScraperService::class);
                    $description = $scraper->scrapeDescriptionByAsin($amazonData['amazon_asin']);
                    if ($description) {
                        $amazonData['description'] = $description;
                    }
                }

                $filledFields = $this->updateBookWithAmazonDataAdmin($book, $amazonData, true);
                Log::info("Successfully enriched book {$book->id} with Amazon API");

                return [
                    'success' => true,
                    'message' => 'Book enriched via Amazon API',
                    'source' => 'api',
                    'fields_filled' => $filledFields,
                ];
            }

            Log::info("Amazon API returned no data for book {$book->id}, manual URL needed");

            return [
                'success' => false,
                'message' => 'Amazon API could not find this book. Please provide Amazon URL manually.',
                'source' => null,
                'fields_filled' => [],
            ];

        } catch (\Exception $e) {
            Log::error("Amazon API failed for book {$book->id}: {$e->getMessage()}");

            return [
                'success' => false,
                'message' => 'Amazon API error: '.$e->getMessage(),
                'source' => null,
                'fields_filled' => [],
            ];
        }
    }

    /**
     * Update book with Amazon data (admin version - can force overwrite)
     * Returns list of fields that were filled
     */
    private function updateBookWithAmazonDataAdmin(Book $book, array $amazonData, bool $forceUpdate = false): array
    {
        $updateData = [
            'asin_status' => 'completed',
            'asin_processed_at' => now(),
        ];

        $filledFields = [];

        // Always update ASIN if available
        if (isset($amazonData['amazon_asin']) && ! empty($amazonData['amazon_asin'])) {
            $updateData['amazon_asin'] = $amazonData['amazon_asin'];
            $filledFields[] = 'amazon_asin';
        }

        // Update thumbnail if Amazon has one and (book doesn't have one OR current is placeholder OR force update)
        $needsThumbnail = empty($book->thumbnail) || $this->isPlaceholderThumbnail($book->thumbnail);
        if (! empty($amazonData['thumbnail']) && ($forceUpdate || $needsThumbnail)) {
            $updateData['thumbnail'] = $amazonData['thumbnail'];
            $filledFields[] = 'thumbnail';
        }

        // Update ISBN if Amazon has one and book doesn't
        if (! empty($amazonData['isbn']) && empty($book->isbn)) {
            $updateData['isbn'] = $amazonData['isbn'];
            $filledFields[] = 'isbn';
        }

        // Add physical dimensions if available
        if (! empty($amazonData['height']) && ($forceUpdate || empty($book->height))) {
            $updateData['height'] = $amazonData['height'];
            $filledFields[] = 'height';
        }
        if (! empty($amazonData['width']) && ($forceUpdate || empty($book->width))) {
            $updateData['width'] = $amazonData['width'];
            $filledFields[] = 'width';
        }
        if (! empty($amazonData['thickness']) && ($forceUpdate || empty($book->thickness))) {
            $updateData['thickness'] = $amazonData['thickness'];
            $filledFields[] = 'thickness';
        }

        // Update other fields if missing (or force update)
        if (! empty($amazonData['page_count']) && ($forceUpdate || empty($book->page_count))) {
            $updateData['page_count'] = $amazonData['page_count'];
            $filledFields[] = 'page_count';
        }

        if (! empty($amazonData['description'])) {
            $existingLength = strlen($book->description ?? '');
            $newLength = strlen($amazonData['description']);
            // Update if: forced, no existing description, OR Amazon description is significantly longer (>50% more)
            if ($forceUpdate || $existingLength === 0 || $newLength > $existingLength * 1.5) {
                $updateData['description'] = $amazonData['description'];
                $filledFields[] = 'description';
            }
        }

        if (! empty($amazonData['publisher']) && ($forceUpdate || empty($book->publisher))) {
            $updateData['publisher'] = $amazonData['publisher'];
            $filledFields[] = 'publisher';
        }

        if (! empty($amazonData['authors']) && ($forceUpdate || empty($book->authors))) {
            $updateData['authors'] = $amazonData['authors'];
            $filledFields[] = 'authors';
        }

        $book->update($updateData);

        Log::info("Updated book {$book->id} with Amazon data (admin)", [
            'fields_updated' => $filledFields,
            'force_update' => $forceUpdate,
        ]);

        return $filledFields;
    }

    /**
     * Enrich book with Amazon data synchronously
     * Returns array with success status and filled fields
     */
    public function enrichBookWithAmazon(Book $book): array
    {
        try {
            // Skip if book already has ASIN
            if ($book->amazon_asin) {
                $book->update([
                    'asin_status' => 'completed',
                    'asin_processed_at' => now(),
                ]);
                Log::info("Book {$book->id} already has ASIN, marking as completed");

                return [
                    'success' => true,
                    'message' => 'Book already has ASIN',
                    'fields_filled' => [],
                ];
            }

            Log::info("Starting Amazon enrichment for book: {$book->title} (ID: {$book->id})");

            $amazonData = $this->searchAmazonBook($book);

            if ($amazonData) {
                $filledFields = $this->updateBookWithAmazonData($book, $amazonData);
                Log::info("Successfully enriched book {$book->id} with Amazon data");

                return [
                    'success' => true,
                    'message' => 'Book enriched with Amazon data',
                    'fields_filled' => $filledFields,
                ];
            } else {
                $book->update([
                    'asin_status' => 'failed',
                    'asin_processed_at' => now(),
                ]);
                Log::warning("Could not find Amazon data for book {$book->id}: {$book->title}");

                return [
                    'success' => false,
                    'message' => 'Could not find Amazon data',
                    'fields_filled' => [],
                ];
            }

        } catch (\Exception $e) {
            $book->update([
                'asin_status' => 'failed',
                'asin_processed_at' => now(),
            ]);
            Log::error("Failed to enrich book {$book->id} with Amazon data: {$e->getMessage()}");

            return [
                'success' => false,
                'message' => 'Error enriching with Amazon: '.$e->getMessage(),
                'fields_filled' => [],
            ];
        }
    }

    /**
     * Get book data by ASIN using Amazon APIs (PA-API first, then Creators API)
     * Used when the user provides a direct Amazon URL with a known ASIN.
     * Falls back through providers in order: PA-API → Creators API
     */
    public function getBookByAsin(string $asin, string $region = 'US'): ?array
    {
        $factory = app(AmazonProviderFactory::class);
        $options = ['region' => $region];
        $bookData = null;

        // 1. Try PA-API first
        $paApi = $factory->getPaApiProvider();
        if ($paApi->isEnabled()) {
            try {
                Log::info("getBookByAsin: Trying PA-API for ASIN {$asin} in region {$region}");
                $result = $paApi->getItems([$asin], $options);
                if ($result['success'] && ! empty($result['books'])) {
                    Log::info("getBookByAsin: PA-API found data for ASIN {$asin}");
                    $bookData = $result['books'][0];
                }
            } catch (\Exception $e) {
                Log::warning("getBookByAsin: PA-API failed for ASIN {$asin}: {$e->getMessage()}");
            }
        }

        // 2. Try Creators API
        if (! $bookData) {
            $creators = $factory->getCreatorsProvider();
            if ($creators->isEnabled()) {
                try {
                    Log::info("getBookByAsin: Trying Creators API for ASIN {$asin} in region {$region}");
                    $result = $creators->getItems([$asin], $options);
                    if ($result['success'] && ! empty($result['books'])) {
                        Log::info("getBookByAsin: Creators API found data for ASIN {$asin}");
                        $bookData = $result['books'][0];
                    }
                } catch (\Exception $e) {
                    Log::warning("getBookByAsin: Creators API failed for ASIN {$asin}: {$e->getMessage()}");
                }
            }
        }

        if (! $bookData) {
            Log::info("getBookByAsin: No API returned data for ASIN {$asin}");

            return null;
        }

        // 3. If API returned no description, scrape it from the product page
        if (empty($bookData['description'])) {
            Log::info("getBookByAsin: API returned no description for ASIN {$asin}, scraping product page");
            $scraper = app(AmazonScraperService::class);
            $description = $scraper->scrapeDescriptionByAsin($asin, $region);
            if ($description) {
                $bookData['description'] = $description;
                Log::info("getBookByAsin: Scraped description for ASIN {$asin}");
            }
        }

        return $bookData;
    }

    /**
     * Get book data for an Amazon product URL: official API by ASIN first, scraper fills the gaps.
     *
     * Scraping alone is unreliable from the server: Amazon often answers its IP with a
     * bot wall at HTTP 200, which used to produce "Untitled" books with no data.
     *
     * @return array|null Book data (title, authors, isbn, ...) plus 'source' and 'region', or null when no title was found
     */
    public function getBookDataFromUrl(string $url): ?array
    {
        $scraper = app(AmazonScraperService::class);
        $region = AmazonScraperService::getRegionFromUrl($url);
        $asin = $scraper->extractAsinFromUrl($url) ?? $scraper->resolveAsinFromShortUrl($url);

        $data = $asin ? $this->getBookByAsin($asin, $region) : null;
        $source = $data ? 'api' : null;

        $scraped = $scraper->extractFromUrl($url);
        if ($scraped) {
            $scraped['title'] = $scraped['extracted_title'] ?? null;
            $data ??= [];
            foreach (['title', 'amazon_asin', 'description', 'thumbnail', 'authors', 'isbn', 'page_count', 'publisher', 'published_date', 'height', 'width', 'thickness'] as $field) {
                if (empty($data[$field]) && ! empty($scraped[$field])) {
                    $data[$field] = $scraped[$field];
                }
            }
            // The scraper gets the real synopsis; the API often returns only feature bullets
            if (strlen($scraped['description'] ?? '') > strlen($data['description'] ?? '')) {
                $data['description'] = $scraped['description'];
            }
            $source = $source ? 'api+scraper' : 'scraper';
        }

        if (empty($data['title'])) {
            return null;
        }

        $regionToLanguage = ['BR' => 'pt-BR', 'US' => 'en', 'UK' => 'en', 'CA' => 'en', 'DE' => 'de', 'FR' => 'fr', 'ES' => 'es', 'IT' => 'it', 'JP' => 'ja'];
        $data['language'] ??= $regionToLanguage[$region] ?? 'pt-BR';
        $data['amazon_asin'] ??= $asin;

        return [...$data, 'source' => $source, 'region' => $region];
    }

    /**
     * Search for book data on Amazon using the configured provider (Creators API or PA-API)
     */
    private function searchAmazonBook(Book $book): ?array
    {
        try {
            $factory = app(AmazonProviderFactory::class);

            if (! $factory->isAnyProviderEnabled()) {
                Log::warning("No Amazon provider is enabled for book {$book->id}");

                return null;
            }

            $amazonProvider = $factory->create();

            Log::info("Using {$amazonProvider->getName()} for book {$book->id}");

            // Build search query - prefer ISBN, fallback to title + author
            $searchQuery = $this->buildSearchQuery($book);

            $result = $amazonProvider->search($searchQuery);

            if ($result['success'] && ! empty($result['books'])) {
                $amazonBook = BookMatcher::best($result['books'], $book->title, $book->authors, $book->isbn);

                if ($amazonBook) {
                    Log::info("Found Amazon data for book {$book->id}", [
                        'asin' => $amazonBook['amazon_asin'],
                        'source' => $amazonProvider->getName(),
                    ]);

                    return $amazonBook;
                }

                Log::warning("Amazon result doesn't match our book {$book->id}");
            } else {
                Log::info("No Amazon results found for book {$book->id}");
            }
        } catch (\Exception $e) {
            Log::error("Amazon search failed for book {$book->id}: {$e->getMessage()}");
        }

        return null;
    }

    /**
     * Build search query for Amazon search
     */
    private function buildSearchQuery(Book $book): string
    {
        if (! empty($book->isbn)) {
            return $book->isbn;
        }

        $query = $book->title;
        if (! empty($book->authors)) {
            $query .= ' '.$book->authors;
        }

        return trim($query);
    }

    /**
     * Normalize ISBN by removing hyphens, spaces and other formatting
     */
    private function normalizeIsbn(string $isbn): string
    {
        return preg_replace('/[^0-9X]/i', '', $isbn);
    }

    /**
     * Convert an ISBN-10 to ISBN-13 format. Returns as-is if already ISBN-13.
     */
    private function toIsbn13(string $isbn): string
    {
        if (strlen($isbn) === 13) {
            return $isbn;
        }

        if (strlen($isbn) !== 10) {
            return $isbn;
        }

        // Take first 9 digits, prepend 978
        $base = '978'.substr($isbn, 0, 9);

        // Calculate ISBN-13 check digit
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += intval($base[$i]) * ($i % 2 === 0 ? 1 : 3);
        }
        $check = (10 - ($sum % 10)) % 10;

        return $base.$check;
    }

    /**
     * Resolve a print book's ASIN from its ISBN: for printed books Amazon's ASIN is the ISBN-10.
     *
     * Needs no API, credentials or scraping (all unavailable to the server). The image CDN, which
     * doesn't block servers, confirms the ASIN exists: a real one returns its cover as JPEG, an
     * unknown one a 43-byte GIF.
     */
    public function resolveAsinFromIsbn(?string $isbn): ?string
    {
        // Only real ISBNs; the column also holds Google/OCLC ids like "UOM:39015..." whose digits could pass a checksum
        if (! $isbn || ! preg_match('/^[0-9][0-9\- ]{8,15}[0-9Xx]$/', trim($isbn))) {
            return null;
        }

        $digits = $this->normalizeIsbn(trim($isbn));
        $isbn10 = match (true) {
            strlen($digits) === 10 => strtoupper($digits),
            // A 978 ISBN-13 with a valid checksum maps to the ISBN-10 sharing its nine core digits
            strlen($digits) === 13 && str_starts_with($digits, '978') && $this->toIsbn13(substr($digits, 3, 9).'0') === $digits => $this->isbn10CheckDigit(substr($digits, 3, 9)),
            default => null, // 979 ISBNs have no ISBN-10
        };

        if (! $isbn10 || $this->isbn10CheckDigit(substr($isbn10, 0, 9)) !== $isbn10) {
            return null;
        }

        try {
            $response = Http::timeout(5)->get(self::coverUrl($isbn10));

            return $response->successful() && str_contains($response->header('Content-Type'), 'jpeg') ? $isbn10 : null;
        } catch (\Throwable $e) {
            Log::warning("resolveAsinFromIsbn: CDN check failed for {$isbn10}: {$e->getMessage()}");

            return null;
        }
    }

    /**
     * The cover of an ASIN, at 500px, the largest this address serves
     */
    public static function coverUrl(string $asin): string
    {
        return "https://m.media-amazon.com/images/P/{$asin}.01._SCLZZZZZZZ_.jpg";
    }

    /**
     * Append the ISBN-10 check digit to its first nine digits
     */
    private function isbn10CheckDigit(string $nineDigits): string
    {
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += (10 - $i) * (int) $nineDigits[$i];
        }
        $check = (11 - ($sum % 11)) % 11;

        return $nineDigits.($check === 10 ? 'X' : $check);
    }

    /**
     * Update book with Amazon data
     * Returns list of fields that were filled
     */
    private function updateBookWithAmazonData(Book $book, array $amazonData): array
    {
        $updateData = [
            'asin_status' => 'completed',
            'asin_processed_at' => now(),
        ];

        $filledFields = [];
        // The ASIN of a printed book is its ISBN-10
        $amazonData = Arr::except($amazonData, BookCompleter::forbidden($book, [...$amazonData, 'isbn_10' => $amazonData['isbn_10'] ?? $amazonData['amazon_asin'] ?? null]));

        // Phase 2: Full data update (when PA-API is available)
        if (isset($amazonData['amazon_asin']) && ! empty($amazonData['amazon_asin'])) {
            $updateData['amazon_asin'] = $amazonData['amazon_asin'];
            $filledFields[] = 'amazon_asin';

            // Update thumbnail if Amazon has one and book doesn't
            if (! empty($amazonData['thumbnail']) && empty($book->thumbnail)) {
                $updateData['thumbnail'] = $amazonData['thumbnail'];
                $filledFields[] = 'thumbnail';
            }

            // Add physical dimensions if available
            if (! empty($amazonData['height']) && empty($book->height)) {
                $updateData['height'] = $amazonData['height'];
                $filledFields[] = 'height';
            }
            if (! empty($amazonData['width']) && empty($book->width)) {
                $updateData['width'] = $amazonData['width'];
                $filledFields[] = 'width';
            }
            if (! empty($amazonData['thickness']) && empty($book->thickness)) {
                $updateData['thickness'] = $amazonData['thickness'];
                $filledFields[] = 'thickness';
            }

            // Update other fields if missing
            if (! empty($amazonData['page_count']) && empty($book->page_count)) {
                $updateData['page_count'] = $amazonData['page_count'];
                $filledFields[] = 'page_count';
            }

            if (! empty($amazonData['description'])) {
                $existingLength = strlen($book->description ?? '');
                $newLength = strlen($amazonData['description']);
                // Update if: no existing description, OR Amazon description is significantly longer (>50% more)
                if ($existingLength === 0 || $newLength > $existingLength * 1.5) {
                    $updateData['description'] = $amazonData['description'];
                    $filledFields[] = 'description';
                }
            }

            if (! empty($amazonData['publisher']) && empty($book->publisher)) {
                $updateData['publisher'] = $amazonData['publisher'];
                $filledFields[] = 'publisher';
            }

            if (! empty($amazonData['authors']) && empty($book->authors)) {
                $updateData['authors'] = $amazonData['authors'];
                $filledFields[] = 'authors';
            }
        }

        $book->update($updateData);

        Log::info("Updated book {$book->id} with Amazon data", [
            'fields_updated' => array_keys($updateData),
            'has_asin' => isset($updateData['amazon_asin']),
        ]);

        return $filledFields;
    }

    /**
     * Check if a thumbnail URL is a placeholder or likely invalid
     */
    private function isPlaceholderThumbnail(?string $url): bool
    {
        if (empty($url)) {
            return true;
        }

        // Check for placeholder IDs in Google Books URLs
        if (str_contains($url, 'books.google.com')) {
            // id=test or similar placeholder IDs
            if (preg_match('/[?&]id=(test|placeholder|dummy|example|sample|xxx)/i', $url)) {
                return true;
            }
        }

        // Check for known placeholder image URLs
        $placeholderPatterns = [
            'placeholder',
            'no-image',
            'noimage',
            'no_image',
            'default-cover',
            'default_cover',
            'missing-cover',
        ];

        $urlLower = strtolower($url);
        foreach ($placeholderPatterns as $pattern) {
            if (str_contains($urlLower, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
