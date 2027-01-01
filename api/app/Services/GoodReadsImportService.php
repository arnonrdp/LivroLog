<?php

namespace App\Services;

use App\Exceptions\GoogleBooksDailyLimitException;
use App\Models\Book;
use App\Models\Review;
use App\Models\User;
use App\Services\Amazon\AmazonProviderFactory;
use App\Services\Providers\GoogleBooksProvider;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class GoodReadsImportService
{
    public const IMPORTED = 'imported';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    public const POSTPONED = 'postponed';

    public const OUT_OF_QUOTA = 'out_of_quota';

    private bool $waitsForQuota = true;

    public function __construct(private AmazonProviderFactory $amazon, private GoogleBooksProvider $google, private BrazilianEditionFinder $brazilian, private BookCompleter $completer) {}

    /**
     * Import one CSV row. Never changes what is already on the shelf or in a review.
     *
     * An API that is down or over its limit did not say the book does not exist: the row is
     * postponed, and only the last try gives up on the APIs and uses the row's own data.
     * A pasted line has no data of its own, so without a sure match it fails and the reader chooses.
     *
     * @param  bool  $waitsForQuota  A book that needs Google after its daily limit is left for another
     *                               day, whatever the try; if false, the limit is like any other failure
     */
    public function importRow(User $user, array $row, bool $lastTry = false, bool $waitsForQuota = true): string
    {
        $this->waitsForQuota = $waitsForQuota;
        $title = trim($row['Title'] ?? '');

        if ($title === '') {
            return self::FAILED;
        }

        try {
            $book = $this->findOrCreateBook($user, $title, trim($row['Author'] ?? ''), $this->isbn($row), $this->asin($row), $row, $lastTry);

            if (! $book) {
                return $book === false ? self::FAILED : self::POSTPONED;
            }

            $alreadyOnShelf = $user->books()->where('books.id', $book->id)->exists();

            if (! $alreadyOnShelf) {
                if (! $book->wasRecentlyCreated) {
                    $this->completer->complete($book, import: true);
                }

                $readAt = $this->parseDate($row['Date Read'] ?? '');

                $user->books()->attach($book->id, [
                    'added_at' => now(),
                    'read_at' => $readAt,
                    'reading_status' => $this->readingStatus($row['Exclusive Shelf'] ?? '', $readAt !== null || (float) ($row['My Rating'] ?? 0) > 0),
                ]);
            }

            $this->importReview($user, $book, $row);

            return $alreadyOnShelf ? self::SKIPPED : self::IMPORTED;
        } catch (GoogleBooksDailyLimitException) {
            return self::OUT_OF_QUOTA;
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
    private function readingStatus(string $shelf, bool $looksRead): string
    {
        $shelf = strtr(strtolower(trim($shelf)), '- ', '__');

        return match ($shelf) {
            'to_read' => 'want_to_read',
            'currently_reading' => 'reading',
            'want_to_read', 'reading', 'read', 'abandoned', 'on_hold', 're_reading' => $shelf,
            // No such column, or a shelf the reader named themselves: a date or a rating tells it was read
            default => $looksRead ? 'read' : 'want_to_read',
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
     * They arrive public, like the ones written here; the import screen says so.
     */
    private function importReview(User $user, Book $book, array $row): void
    {
        $stars = (float) ($row['My Rating'] ?? 0);
        // Whole stars only: Skoob's 4.5 becomes 4, but its lowest rating, 0.5, is still a rating
        $rating = $stars > 0 ? max(1, (int) $stars) : 0;

        if ($rating < 1 || $rating > 5) {
            return;
        }

        $content = preg_replace('#<br\s*/?>#i', "\n", $row['My Review'] ?? '');
        $content = trim(html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        Review::firstOrCreate(['user_id' => $user->id, 'book_id' => $book->id], [
            'content' => $content,
            'rating' => $rating,
            'visibility_level' => 'public',
            'is_spoiler' => filter_var($row['Spoiler'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ]);
    }

    /**
     * Skoob exporters write 0 when there is no ISBN, and GoodReads wraps it as ="..."
     */
    private function isbn(array $row): ?string
    {
        return BookMatcher::isbn13($row['ISBN13'] ?? null) ?? BookMatcher::isbn13($row['ISBN'] ?? null);
    }

    /**
     * Kindle books have no ISBN, so Skoob exporters put the ASIN in its column
     */
    private function asin(array $row): ?string
    {
        foreach ([$row['ISBN13'] ?? '', $row['ISBN'] ?? ''] as $code) {
            if (preg_match('/^\W*(B[0-9A-Z]{9})\W*$/i', $code, $match)) {
                return strtoupper($match[1]);
            }
        }

        return null;
    }

    /**
     * The book from our catalogue, from the book APIs or, when nobody knows it, from the row itself.
     * Null when an API could not answer and there is still time to ask again; false for a
     * pasted line that is nobody's or could be more than one book.
     */
    private function findOrCreateBook(User $user, string $title, string $author, ?string $isbn, ?string $asin, array $row, bool $lastTry): Book|false|null
    {
        $pasted = isset($row['Pasted']);
        $found = null;

        // Our catalogue may know only one of the two authors of a title, so a title alone asks the APIs first
        if ($pasted && $author === '') {
            [$found, $allAnswered] = $this->searchApis($title, '', null, null);
            $author = trim(explode(',', $found['authors'] ?? '')[0]);

            if ($author === '') {
                return $allAnswered || $lastTry ? false : null;
            }
        }

        // The file did not say which edition it is, so the Brazilian one is the best guess
        $brazilian = fn (mixed $book) => ! $isbn && ! $asin && BookMatcher::isForeignEdition($book)
            ? $this->brazilianEdition($this->plainTitle($title), $author)
            : null;

        if ($book = $this->findInCatalogue($user, $title, $author, $isbn, $asin)) {
            $edition = $user->books()->where('books.id', $book->id)->exists() ? null : $brazilian($book);

            return $edition ? $this->bookFromApi($edition, $author, null) : $book;
        }

        if (! $found) {
            [$found, $allAnswered, $isbn] = $this->searchApis($title, $author, $isbn, $asin);
        }

        if ($found) {
            $found = $brazilian($found) ?? $found;

            return $this->bookFromApi($found, $author, $isbn);
        }

        if (! $allAnswered && ! $lastTry) {
            return null;
        }

        return $pasted ? false : $this->bookFromRow($title, $author, $isbn, $asin, $row);
    }

    private function findInCatalogue(User $user, string $title, string $author, ?string $isbn, ?string $asin): ?Book
    {
        $book = BookMatcher::best(Book::whereIn('isbn', BookMatcher::isbnForms($isbn))->get(), $title, $author, $isbn)
            ?? ($asin ? Book::where('amazon_asin', $asin)->get()->first(fn (Book $book) => BookMatcher::plausible($book, $title, $author)) : null);

        if ($book) {
            return $book;
        }

        // The database only narrows it down by one word; "Duna" is also in "Messias de Duna"
        preg_match_all('/[\p{L}\p{N}]+/u', $this->plainTitle($title), $words);
        $word = collect($words[0])->sortByDesc(fn (string $word) => mb_strlen($word))->first();

        if ($word === null) {
            return null;
        }

        $sameTitle = fn (Collection $books) => $books->filter(fn (Book $book) => BookMatcher::sameTitle($title, $book->title, $book->subtitle));

        // Another edition already on the shelf is still the same book to the reader
        return BookMatcher::best($sameTitle($user->books()->where('title', 'like', "%{$word}%")->get()), $title, $author)
            ?? BookMatcher::best($sameTitle(Book::where('title', 'like', "%{$word}%")->get()), $title, $author);
    }

    /**
     * Without the notes GoodReads adds, like "(Duna, #1)", which are not part of any title
     */
    private function plainTitle(string $title): string
    {
        return trim(preg_replace('/\s*\([^)]*\)/u', '', $title)) ?: $title;
    }

    /**
     * Ask each API by ISBN and then by title and author, until one has the right book
     *
     * @return array{?array, bool, ?string} The book, whether every API gave an answer, and the ISBN unless it is another book's
     *
     * @throws GoogleBooksDailyLimitException
     */
    private function searchApis(string $title, string $author, ?string $isbn, ?string $asin): array
    {
        $plainTitle = $this->plainTitle($title);

        $searches = [[trim("{$plainTitle} {$author}"), ['title' => $plainTitle, 'author' => $author]]];

        // "O Auto da Compadecida" is catalogued as "Auto da Compadecida"; the matcher ignores the article anyway
        $withoutArticle = preg_replace('/^(o|a|os|as|um|uma|the|an) (?=\S)/iu', '', $plainTitle);
        if ($withoutArticle !== $plainTitle) {
            $searches[] = [trim("{$withoutArticle} {$author}"), ['title' => $withoutArticle, 'author' => $author]];
        }

        if ($isbn) {
            array_unshift($searches, [$isbn, []]);
        }

        $amazon = $this->amazon->create();
        $allAnswered = true;

        if ($asin) {
            $result = $amazon->getItems([$asin], ['region' => 'BR']);
            $allAnswered = ! ($result['retry'] ?? false);
            $book = $result['books'][0] ?? null;

            if ($book && BookMatcher::plausible($book, $title, $author)) {
                return [$book, true, $isbn];
            }
        }

        foreach ([$amazon, $this->google] as $api) {
            foreach ($searches as [$query, $options]) {
                $result = $api->search($query, ['region' => 'BR', 'pages' => 1, 'import' => true, ...$options]);
                $match = BookMatcher::best($result['books'], $title, $author, $isbn);

                if ($match) {
                    return [$match, true, $isbn];
                }

                // The file has the ISBN of some other book, whose cover it would bring
                if ($query === $isbn && $result['books']) {
                    $isbn = null;
                }

                if ($this->waitsForQuota && ($result['daily_limit'] ?? false)) {
                    throw new GoogleBooksDailyLimitException;
                }

                $allAnswered = $allAnswered && ! ($result['retry'] ?? false);
            }
        }

        return [null, $allAnswered, $isbn];
    }

    private function brazilianEdition(string $title, string $author): ?array
    {
        try {
            return $this->brazilian->find($title, $author, import: true);
        } catch (GoogleBooksDailyLimitException $e) {
            return $this->waitsForQuota ? throw $e : null;
        }
    }

    private function bookFromApi(array $found, string $author, ?string $rowIsbn): Book
    {
        $isbn = BookMatcher::isbn13($found['isbn_13'] ?? null) ?? BookMatcher::isbn13($found['isbn'] ?? null);
        $asin = $found['amazon_asin'] ?? null;
        $googleId = $found['google_id'] ?? null;

        // The API's title or ISBN often differs from the CSV's, so the book may be here after all
        $book = Book::whereIn('isbn', BookMatcher::isbnForms($isbn))
            ->when($asin, fn ($query) => $query->orWhere('amazon_asin', $asin))
            ->when($googleId, fn ($query) => $query->orWhere('google_id', $googleId))
            ->first();

        if ($book) {
            return $book;
        }

        // Another edition of the reader's book: the work is the same, but not its cover, its synopsis, who published it, when and how long it is
        if ($rowIsbn = $isbn === $rowIsbn ? null : $this->unusedIsbn($rowIsbn)) {
            $found = Arr::except($found, ['thumbnail', 'description', 'publisher', 'page_count', 'published_date']);
            [$isbn, $asin, $googleId] = [$rowIsbn, null, null];
        }

        if (BookMatcher::hasForeignSynopsis($found)) {
            unset($found['description']);
        }

        return $this->createBook([
            ...array_intersect_key($found, array_flip(['title', 'subtitle', 'authors', 'thumbnail', 'description', 'publisher', 'page_count', 'categories', 'maturity_rating'])),
            'authors' => ($found['authors'] ?? null) ?: $author,
            'isbn' => $isbn,
            'google_id' => $googleId,
            'published_date' => $this->publishedDate($found['published_date'] ?? null),
            'language' => BookMatcher::languageCode($found['language'] ?? null),
            'info_quality' => 'complete',
            'enriched_at' => now(),
            ...($asin ? ['amazon_asin' => $asin, 'asin_status' => 'completed', 'asin_processed_at' => now()] : []),
        ]);
    }

    private function bookFromRow(string $title, string $author, ?string $isbn, ?string $asin, array $row): Book
    {
        $pages = (int) ($row['Number of Pages'] ?? 0);

        return $this->createBook([
            'title' => $title,
            'subtitle' => trim($row['Subtitle'] ?? ''),
            'authors' => $author,
            'isbn' => $this->unusedIsbn($isbn),
            'publisher' => trim($row['Publisher'] ?? ''),
            'published_date' => $this->publishedDate(trim($row['Year Published'] ?? '') ?: trim($row['Original Publication Year'] ?? '')),
            'page_count' => $pages > 0 && $pages < 100000 ? $pages : null,
            ...($asin && Book::where('amazon_asin', $asin)->doesntExist() ? ['amazon_asin' => $asin, 'asin_status' => 'completed', 'asin_processed_at' => now()] : []),
        ]);
    }

    /**
     * A code that is already on another book is a mistake in the file
     */
    private function unusedIsbn(?string $isbn): ?string
    {
        return Book::whereIn('isbn', BookMatcher::isbnForms($isbn))->exists() ? null : $isbn;
    }

    private function createBook(array $data): Book
    {
        foreach (['title', 'subtitle', 'authors', 'publisher'] as $field) {
            $data[$field] = isset($data[$field]) ? mb_substr($data[$field], 0, 255) : null;
        }

        // Empty values are left to the column defaults
        $book = Book::create(array_filter($data, fn (mixed $value) => $value !== null && $value !== ''));

        Log::info('Created book from an import', ['book_id' => $book->id, 'title' => $book->title, 'isbn' => $book->isbn]);

        return $book->refresh();
    }

    /**
     * "2019", "2019-05" or a full date; a year alone is kept as January 1st, like in the rest of the catalogue
     */
    private function publishedDate(?string $date): ?string
    {
        if (! preg_match('/^(\d{4})(?:-(\d{2}))?(?:-(\d{2}))?/', (string) $date, $m)) {
            return null;
        }

        [$year, $month, $day] = [(int) $m[1], (int) ($m[2] ?? 1), (int) ($m[3] ?? 1)];

        return $year >= 1000 && $year <= now()->year + 1 && checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }
}
