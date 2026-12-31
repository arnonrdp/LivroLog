<?php

namespace App\Services;

use App\Models\Book;
use App\Models\Review;
use App\Models\User;
use App\Services\Amazon\AmazonProviderFactory;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class GoodReadsImportService
{
    public const IMPORTED = 'imported';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    public function __construct(private AmazonProviderFactory $amazon) {}

    /**
     * Import one CSV row. Never changes what is already on the shelf or in a review.
     */
    public function importRow(User $user, array $row): string
    {
        $title = trim($row['Title'] ?? '');

        if ($title === '') {
            return self::FAILED;
        }

        try {
            $book = $this->findOrCreateBook($title, trim($row['Author'] ?? ''), $this->isbn($row));

            if (! $book) {
                return self::FAILED;
            }

            $alreadyOnShelf = $user->books()->where('books.id', $book->id)->exists();

            if (! $alreadyOnShelf) {
                $readAt = $this->parseDate($row['Date Read'] ?? '');

                $user->books()->attach($book->id, [
                    'added_at' => now(),
                    'read_at' => $readAt,
                    'reading_status' => $this->readingStatus($row['Exclusive Shelf'] ?? '', $readAt !== null),
                ]);
            }

            $this->importReview($user, $book, $row);

            return $alreadyOnShelf ? self::SKIPPED : self::IMPORTED;
        } catch (\Exception $e) {
            Log::error('Error importing book from GoodReads', [
                'title' => $title,
                'error' => $e->getMessage(),
            ]);

            return self::FAILED;
        }
    }

    /**
     * The date alone is not enough: GoodReads leaves Date Read empty on most read books.
     */
    private function readingStatus(string $shelf, bool $hasReadDate): string
    {
        $shelf = strtr(strtolower(trim($shelf)), '- ', '__');

        return match ($shelf) {
            'to_read' => 'want_to_read',
            'currently_reading' => 'reading',
            'read', 'abandoned', 'on_hold', 're_reading' => $shelf,
            // No such column, or a shelf the reader named themselves
            default => $hasReadDate ? 'read' : 'want_to_read',
        };
    }

    /**
     * GoodReads writes year first. Anything else is ambiguous (05/12 or 12/05), so no date beats a wrong one.
     */
    private function parseDate(string $date): ?Carbon
    {
        if (! preg_match('#^(\d{4})[/-](\d{1,2})[/-](\d{1,2})$#', trim($date), $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return Carbon::create((int) $m[1], (int) $m[2], (int) $m[3]);
    }

    /**
     * Reviews need a rating here, so a text without stars (GoodReads exports 0) is not imported.
     * They arrive private: publishing years of old reviews at once is the reader's call.
     */
    private function importReview(User $user, Book $book, array $row): void
    {
        $rating = (int) ($row['My Rating'] ?? 0);

        if ($rating < 1 || $rating > 5) {
            return;
        }

        $content = preg_replace('#<br\s*/?>#i', "\n", $row['My Review'] ?? '');
        $content = trim(html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        Review::firstOrCreate(['user_id' => $user->id, 'book_id' => $book->id], [
            'content' => $content,
            'rating' => $rating,
            'visibility_level' => 'private',
            'is_spoiler' => filter_var($row['Spoiler'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ]);
    }

    /**
     * GoodReads wraps ISBNs as ="..." and writes ="" when there is none
     */
    private function isbn(array $row): string
    {
        $clean = fn (string $isbn): string => preg_replace('/[^0-9X]/i', '', $isbn);

        return $clean($row['ISBN13'] ?? '') ?: $clean($row['ISBN'] ?? '');
    }

    /**
     * Find existing book or create from Amazon
     */
    private function findOrCreateBook(string $title, string $author, string $isbn): ?Book
    {
        // Try finding by ISBN
        if ($isbn !== '') {
            $book = Book::where('isbn', $isbn)->first();
            if ($book) {
                return $book;
            }
        }

        // Try finding by title + author
        $book = Book::where('title', 'like', "%{$title}%")
            ->where('authors', 'like', "%{$author}%")
            ->first();

        if ($book) {
            return $book;
        }

        // Search on whichever Amazon API is configured
        $searchQuery = $isbn !== '' ? $isbn : "{$title} {$author}";
        // One page: only the first result is used
        $searchResult = $this->amazon->create()->search($searchQuery, ['region' => 'BR', 'pages' => 1]);

        if (! $searchResult['success'] || empty($searchResult['books'])) {
            Log::warning('Book not found on Amazon', [
                'title' => $title,
                'author' => $author,
                'isbn' => $isbn,
            ]);

            return null;
        }

        // Get first result
        $amazonBook = $searchResult['books'][0];
        $isbn = $amazonBook['isbn'] ?? ($isbn ?: null);

        // Amazon's title or ISBN often differs from the CSV's, so the book may be here after all
        $book = Book::where('amazon_asin', $amazonBook['amazon_asin'])->whereNotNull('amazon_asin')->first()
            ?? Book::where('isbn', $isbn)->whereNotNull('isbn')->first();

        if ($book) {
            return $book;
        }

        // Create book from Amazon data
        $book = Book::create([
            'id' => 'B-'.strtoupper(Str::random(4)).'-'.strtoupper(Str::random(5)),
            'title' => $amazonBook['title'],
            'subtitle' => $amazonBook['subtitle'],
            'authors' => $amazonBook['authors'],
            'isbn' => $isbn,
            'thumbnail' => $amazonBook['thumbnail'],
            'description' => $amazonBook['description'],
            'publisher' => $amazonBook['publisher'],
            'published_date' => $amazonBook['published_date'],
            'page_count' => $amazonBook['page_count'],
            'language' => $amazonBook['language'] ?? 'pt',
            'maturity_rating' => $amazonBook['maturity_rating'],
            'info_link' => $amazonBook['info_link'],
            'preview_link' => $amazonBook['preview_link'],
            'amazon_asin' => $amazonBook['amazon_asin'],
            'asin_status' => 'completed',
            'asin_processed_at' => now(),
            'info_quality' => 'complete',
            'enriched_at' => now(),
        ]);

        Log::info('Created book from Amazon', [
            'book_id' => $book->id,
            'title' => $book->title,
            'asin' => $book->amazon_asin,
        ]);

        return $book;
    }
}
