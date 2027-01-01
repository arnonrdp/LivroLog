<?php

namespace App\Console\Commands;

use App\Models\Book;
use App\Services\BookMatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class LoadBooks extends Command
{
    protected $signature = 'books:load
        {file : One JSON per line: title, authors, language, isbn, source, source_id and, if known, source_work_id, other_titles, publisher, published_date, page_count, format, thumbnail, description}
        {--batch= : Name of the batch, to undo it later with books:unload}
        {--write : Create the books. Without it, only tells what would be created}';

    protected $description = 'Load printed books into the catalogue. Never changes a book that is already there';

    /** @var array<string, string> Every ISBN and ASIN taken, and by which title */
    private array $codes = [];

    /** @var array<string, array> Books by each word of their titles, so that not all are compared with all */
    private array $byWord = [];

    public function handle(): int
    {
        $batch = (string) $this->option('batch');
        $lines = is_readable($this->argument('file')) ? file($this->argument('file'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;

        if ($lines === false || ! preg_match('/^[\w.-]{1,40}$/', $batch)) {
            $this->error('A readable file and a --batch name (up to 40 letters, digits, ".", "-" or "_") are required.');

            return Command::FAILURE;
        }

        [$this->codes, $this->byWord] = [[], []];

        foreach (Book::query()->select('id', 'title', 'subtitle', 'authors', 'isbn', 'amazon_asin')->lazyById() as $book) {
            $this->remember($book->only(['title', 'subtitle', 'authors', 'isbn', 'amazon_asin']));
        }

        [$books, $refused] = [[], []];

        foreach ($lines as $number => $line) {
            $row = json_decode($line, true);
            $book = is_array($row) ? $this->book($row, $batch) : 'not a JSON object';

            if (is_string($book)) {
                $refused[] = ['line' => $number + 1, 'title' => $row['title'] ?? '', 'reason' => $book];

                continue;
            }

            $books[] = $book;
            $this->remember([...$book, 'other_titles' => $row['other_titles'] ?? [], 'loading' => true]);
        }

        if ($this->option('write')) {
            DB::transaction(fn () => array_map(fn (array $book) => Book::create($book), $books));
        }

        foreach ($refused as $refusal) {
            $this->line("line {$refusal['line']}: {$refusal['title']}: {$refusal['reason']}");
        }

        foreach (array_count_values(array_column($books, 'language')) as $language => $count) {
            $this->info("{$language}: {$count}");
        }

        $this->info(count($books).($this->option('write') ? ' created' : ' would be created').', '.count($refused).' refused');

        return Command::SUCCESS;
    }

    /**
     * @return array|string What to create, or why not
     */
    private function book(array $row, string $batch): array|string
    {
        $isbn = BookMatcher::isbn13($row['isbn'] ?? null);

        if (Arr::first(['title', 'authors', 'language', 'source', 'source_id'], fn (string $field) => blank($row[$field] ?? null))) {
            return 'title, authors, language, source or source_id missing';
        }

        if (! $isbn || ! str_starts_with($isbn, '978')) {
            return 'no valid 978 ISBN';
        }

        $asin = BookMatcher::isbnForms($isbn)[1];

        if ($taken = $this->codes[$isbn] ?? $this->codes[$asin] ?? null) {
            return "same ISBN or ASIN as \"{$taken}\"";
        }

        if ($same = $this->sameBook($row)) {
            return "already there as \"{$same}\"";
        }

        if (! BookMatcher::isInLanguage($row['description'] ?? null, $row['language'])) {
            unset($row['description']);
        }

        return [
            ...array_map(fn (mixed $text) => mb_substr((string) $text, 0, 255), Arr::only($row, ['title', 'authors', 'publisher'])),
            ...Arr::only($row, ['language', 'source', 'source_id', 'source_work_id', 'published_date', 'page_count', 'format', 'thumbnail', 'description']),
            'isbn' => $isbn,
            // Set here so that no book of a load asks Amazon for anything
            'amazon_asin' => $asin,
            'asin_status' => 'completed',
            'info_quality' => 'enhanced',
            'loaded_at' => now(),
            'batch' => $batch,
        ];
    }

    private function remember(array $book): void
    {
        foreach ([...BookMatcher::isbnForms($book['isbn'] ?? null), $book['amazon_asin'] ?? null] as $code) {
            if ($code) {
                $this->codes[$code] = $book['title'];
            }
        }

        foreach ([$book['title'], ...$book['other_titles'] ?? []] as $title) {
            foreach ($this->words($title) as $word) {
                $this->byWord[$word][] = [...$book, 'title' => $title, 'known_as' => $book['title']];
            }
        }
    }

    /**
     * A book of the catalogue counts in any language; within the file, each language may have its own edition
     */
    private function sameBook(array $row): ?string
    {
        foreach ([$row['title'], ...$row['other_titles'] ?? []] as $title) {
            foreach ($this->words($title) as $word) {
                foreach ($this->byWord[$word] ?? [] as $book) {
                    if (isset($book['loading']) && $book['language'] !== $row['language']) {
                        continue;
                    }

                    if (BookMatcher::best([$book], $title, $row['authors'])) {
                        return $book['known_as'];
                    }
                }
            }
        }

        return null;
    }

    private function words(string $title): array
    {
        return array_unique(array_filter(explode(' ', BookMatcher::normalize($title)), fn (string $word) => $word !== ''));
    }
}
