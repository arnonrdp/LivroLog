<?php

namespace Tests\Feature;

use App\Jobs\ImportGoodReadsBooks;
use App\Models\Activity;
use App\Models\Book;
use App\Models\GoodReadsImport;
use App\Models\Review;
use App\Models\User;
use App\Services\Amazon\AmazonOAuthTokenManager;
use App\Services\BookMatcher;
use App\Services\GoodReadsImportService;
use App\Services\Providers\AmazonCreatorsProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\MocksAmazonApi;

class GoodReadsImportTest extends TestCase
{
    use MocksAmazonApi, RefreshDatabase;

    private const HEADERS = ['Title', 'Author', 'ISBN', 'ISBN13', 'My Rating', 'Date Read', 'Exclusive Shelf', 'My Review', 'Spoiler', 'Subtitle', 'Publisher', 'Number of Pages', 'Year Published'];

    private User $user;

    private Book $book;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->book = Book::factory()->create(['title' => 'Dom Casmurro', 'authors' => 'Machado de Assis', 'isbn' => '9788535910667']);

        Sanctum::actingAs($this->user);

        config(['services.amazon.creators_api.enabled' => false, 'services.amazon.pa_api_key' => null]);
        $this->fakeGoogle([]);
    }

    /**
     * What Google Books answers to a query that contains each key
     */
    private function fakeGoogle(array $answers): void
    {
        Http::swap(new HttpFactory);
        Http::fake(function (Request $request) use ($answers) {
            foreach ($answers as $query => $volumes) {
                if (str_contains($request['q'] ?? '', $query)) {
                    return Http::response(['items' => array_map(fn (array $volume) => ['id' => 'g'.$volume['industryIdentifiers'][0]['identifier'], 'volumeInfo' => $volume], $volumes)]);
                }
            }

            return Http::response(['totalItems' => 0]);
        });
    }

    private function volume(string $title, string $author, string $isbn, string $language = 'pt-BR', array $more = []): array
    {
        return ['title' => $title, 'authors' => [$author], 'language' => $language, 'industryIdentifiers' => [['type' => 'ISBN_13', 'identifier' => $isbn]], ...$more];
    }

    private function row(array $overrides = []): array
    {
        return [
            'Title' => 'Dom Casmurro',
            'Author' => 'Machado de Assis',
            'ISBN' => '="8535910662"',
            'ISBN13' => '="9788535910667"',
            'My Rating' => '0',
            'Date Read' => '',
            'Exclusive Shelf' => 'to-read',
            ...$overrides,
        ];
    }

    private function import(array ...$rows): TestResponse
    {
        return $this->upload($this->csv(...$rows))->assertAccepted();
    }

    private function upload(string $csv): TestResponse
    {
        return $this->post('/user/goodreads-imports', [
            'file' => UploadedFile::fake()->createWithContent('goodreads_library_export.csv', $csv),
        ], ['Accept' => 'application/json']);
    }

    private function csv(array ...$rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, self::HEADERS, escape: '');
        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn (string $header) => $row[$header] ?? '', self::HEADERS), escape: '');
        }
        rewind($handle);

        return stream_get_contents($handle);
    }

    #[DataProvider('shelves')]
    public function test_exclusive_shelf_sets_the_reading_status(string $shelf, string $dateRead, string $status, ?string $readAt): void
    {
        $this->import($this->row(['Exclusive Shelf' => $shelf, 'Date Read' => $dateRead]));

        $pivot = $this->user->books()->sole()->pivot;
        $this->assertSame($status, $pivot->reading_status);
        $this->assertSame($readAt, $pivot->read_at?->format('Y-m-d'));
    }

    public static function shelves(): array
    {
        return [
            'read without a date' => ['read', '', 'read', null],
            'read with a date' => ['read', '2024/03/09', 'read', '2024-03-09'],
            'reading' => ['currently-reading', '', 'reading', null],
            'to read' => ['to-read', '', 'want_to_read', null],
            'our own status name' => ['on-hold', '', 'on_hold', null],
            'custom shelf with a date' => ['ficcao', '2024/03/09', 'read', '2024-03-09'],
            'no shelf and no date' => ['', '', 'want_to_read', null],
            'ambiguous date is dropped, the book is not' => ['read', '05/12/2023', 'read', null],
        ];
    }

    public function test_rating_and_review_are_imported_as_a_public_review(): void
    {
        $this->import($this->row(['My Rating' => '4', 'My Review' => 'Capitu &amp; Bentinho<br/>"Olhos de ressaca"', 'Spoiler' => 'true']));

        $review = Review::sole();
        $this->assertSame($this->user->id, $review->user_id);
        $this->assertSame($this->book->id, $review->book_id);
        $this->assertSame(4, $review->rating);
        $this->assertSame("Capitu & Bentinho\n\"Olhos de ressaca\"", $review->content);
        $this->assertSame('public', $review->visibility_level);
        $this->assertTrue($review->is_spoiler);
    }

    public function test_rating_without_text_is_imported_and_zero_stars_is_not_a_rating(): void
    {
        $other = Book::factory()->create(['isbn' => '9788535914849']);

        $this->import(
            $this->row(['My Rating' => '5']),
            $this->row(['Title' => $other->title, 'ISBN13' => '9788535914849', 'My Rating' => '0']),
        );

        $this->assertSame(5, Review::sole()->rating);
        $this->assertSame('', Review::sole()->content);
        $this->assertCount(2, $this->user->books);
    }

    private function paste(string $list, string $status = 'read'): TestResponse
    {
        return $this->postJson('/user/goodreads-imports', ['list' => $list, 'reading_status' => $status]);
    }

    public function test_pasted_list_goes_to_the_shelf_with_the_chosen_status(): void
    {
        $this->fakeGoogle([
            'intitle:"1984"' => [$this->volume('1984', 'George Orwell', '9788535914849')],
            'intitle:"Sapiens - Uma breve história da humanidade"' => [$this->volume('Sapiens', 'Yuval Noah Harari', '9788525432186', 'pt-BR', ['subtitle' => 'Uma breve história da humanidade'])],
            'intitle:"Torto Arado"' => [$this->volume('Torto Arado', 'Itamar Vieira Junior', '9786580309313')],
        ]);

        $this->paste("1. Dom Casmurro – Machado de Assis\r\n\n• 1984\n- Torto Arado\tItamar Vieira Junior\nSapiens - Uma breve história da humanidade - Yuval Noah Harari\n---\nDom Casmurro - Machado de Assis", 'reading')->assertAccepted();

        $this->assertEqualsCanonicalizing(['Dom Casmurro', '1984', 'Torto Arado', 'Sapiens'], $this->user->books()->pluck('title')->all());
        $this->assertSame(['reading'], $this->user->books()->pluck('reading_status')->unique()->values()->all());
        $this->getJson('/user/goodreads-imports/latest')->assertJson(['import' => ['total' => 5, 'imported' => 4, 'skipped' => 1, 'failed' => 0]]);
        $this->assertSame(0, Review::count());
    }

    public function test_pasted_line_in_doubt_or_not_found_is_left_to_the_reader(): void
    {
        // Our catalogue knows one "Verity", the API knows that there are two
        Book::factory()->create(['title' => 'Verity', 'authors' => 'Colleen Hoover', 'isbn' => '9788501117847']);
        $this->fakeGoogle(['intitle:"Verity"' => [$this->volume('Verity', 'Colleen Hoover', '9788501117847'), $this->volume('Verity', 'Janice Hardy', '9780061747946')]]);
        $books = Book::count();

        $this->paste("Verity\nUm livro que não existe - Ninguém", 'want_to_read')->assertAccepted();

        $this->getJson('/user/goodreads-imports/latest')->assertJson(['import' => ['imported' => 0, 'failed_titles' => ['Verity', 'Um livro que não existe - Ninguém']]]);
        $this->assertSame([0, $books], [$this->user->books()->count(), Book::count()]);
    }

    public function test_pasted_list_needs_a_status_and_a_reasonable_size(): void
    {
        $this->paste("\n - \n")->assertUnprocessable();
        $this->paste(str_repeat("Duna\n", 201))->assertUnprocessable();
        $this->paste('Duna', 'devoured')->assertUnprocessable();
        $this->postJson('/user/goodreads-imports', ['list' => 'Duna'])->assertUnprocessable();
        $this->postJson('/user/goodreads-imports', ['list' => ['Duna'], 'reading_status' => 'read'])->assertUnprocessable();
        $this->postJson('/user/goodreads-imports')->assertUnprocessable();
    }

    #[DataProvider('halfStars')]
    public function test_half_stars_are_rounded_down_but_never_to_nothing(string $csv, int $rating): void
    {
        $this->import($this->row(['My Rating' => $csv]));

        $this->assertSame($rating, Review::sole()->rating);
    }

    public static function halfStars(): array
    {
        return [['0.5', 1], ['1.0', 1], ['2.5', 2], ['4.5', 4], ['5.0', 5]];
    }

    public function test_import_never_overwrites_shelf_or_review(): void
    {
        $this->user->books()->attach($this->book->id, ['added_at' => now(), 'read_at' => '2020-01-02', 'reading_status' => 'abandoned']);
        Review::factory()->create(['user_id' => $this->user->id, 'book_id' => $this->book->id, 'rating' => 2, 'content' => 'Minha']);

        $this->import($this->row(['Exclusive Shelf' => 'read', 'Date Read' => '2024/03/09', 'My Rating' => '5', 'My Review' => 'Outra']));

        $pivot = $this->user->books()->sole()->pivot;
        $this->assertSame('abandoned', $pivot->reading_status);
        $this->assertSame('2020-01-02', $pivot->read_at->format('Y-m-d'));
        $this->assertSame(2, Review::sole()->rating);
        $this->assertSame('Minha', Review::sole()->content);
    }

    public function test_book_already_on_the_shelf_still_gets_its_missing_review(): void
    {
        $this->user->books()->attach($this->book->id, ['added_at' => now(), 'reading_status' => 'read']);

        $this->import($this->row(['My Rating' => '3']));

        $this->assertSame(3, Review::sole()->rating);
    }

    public function test_isbn10_is_used_when_isbn13_is_blank(): void
    {
        $book = Book::factory()->create(['title' => 'Outro título', 'isbn' => '8535910662']);

        $this->import($this->row(['Title' => 'Título do CSV', 'ISBN13' => '=""']));

        $this->assertSame($book->id, $this->user->books()->sole()->id);
    }

    public function test_private_reviews_do_not_reach_other_readers(): void
    {
        $this->user->books()->attach($this->book->id, ['added_at' => now()]);
        Review::factory()->create(['user_id' => $this->user->id, 'book_id' => $this->book->id, 'visibility_level' => 'private']);

        $this->getJson("/user/books/{$this->book->id}")->assertOk()->assertJsonCount(1, 'reviews');

        $stranger = User::factory()->create();
        $stranger->books()->attach($this->book->id, ['added_at' => now()]);
        Sanctum::actingAs($stranger);

        $this->getJson("/user/books/{$this->book->id}")->assertOk()->assertJsonCount(0, 'reviews');
        $this->getJson("/users/{$this->user->id}/books/{$this->book->id}")->assertOk()->assertJsonCount(0, 'reviews');
        $this->getJson("/books/{$this->book->id}?with=reviews")->assertOk()->assertJsonCount(0, 'reviews');
    }

    public function test_big_file_is_queued_and_imported_in_small_batches(): void
    {
        Queue::fake();
        $books = Book::factory()->count(ImportGoodReadsBooks::BATCH_SIZE + 5)->create();
        $rows = $books->map(fn (Book $book) => $this->row(['Title' => $book->title, 'ISBN13' => $book->isbn]))->all();

        $this->import(...$rows)->assertJsonPath('import.total', 25)->assertJsonPath('import.processed', 0)->assertJsonMissingPath('import.rows');
        $this->assertCount(0, $this->user->books);

        $importer = app(GoodReadsImportService::class);
        Queue::pushed(ImportGoodReadsBooks::class)->sole()->handle($importer);

        $this->getJson('/user/goodreads-imports/latest')
            ->assertJsonPath('import.processed', 20)->assertJsonPath('import.imported', 20)->assertJsonPath('import.active', true);

        Queue::pushed(ImportGoodReadsBooks::class)->last()->handle($importer);

        $this->getJson('/user/goodreads-imports/latest')
            ->assertJsonPath('import.processed', 25)->assertJsonPath('import.imported', 25)->assertJsonPath('import.active', false);
        Queue::assertPushedTimes(ImportGoodReadsBooks::class, 2);
        $this->assertSame(25, $this->user->books()->count());
        $this->assertNull(GoodReadsImport::sole()->rows);
    }

    public function test_batch_ends_early_when_amazon_is_slow(): void
    {
        Queue::fake();
        $this->import($this->row(), $this->row(), $this->row());

        $this->mock(GoodReadsImportService::class)->shouldReceive('importRow')->andReturnUsing(function () {
            $this->travel(25)->seconds();

            return GoodReadsImportService::IMPORTED;
        });
        Queue::pushed(ImportGoodReadsBooks::class)->sole()->handle(app(GoodReadsImportService::class));

        $this->assertSame(1, GoodReadsImport::sole()->processed);
        Queue::assertPushedTimes(ImportGoodReadsBooks::class, 2);
    }

    public function test_row_that_kills_the_job_is_counted_as_failed_and_the_import_goes_on(): void
    {
        Queue::fake();
        $this->import($this->row(['Title' => 'Trava']), $this->row());

        $job = Queue::pushed(ImportGoodReadsBooks::class)->sole();
        $job->failed(new \RuntimeException('timed out'));
        Queue::pushed(ImportGoodReadsBooks::class)->last()->handle(app(GoodReadsImportService::class));

        $import = GoodReadsImport::sole();
        $this->assertSame([2, 1, 1], [$import->processed, $import->imported, $import->failed]);
        $this->assertSame(['Trava'], $import->failed_titles);
    }

    public function test_only_one_import_runs_at_a_time_unless_it_is_dead(): void
    {
        Queue::fake();
        $id = $this->import($this->row())->json('import.id');

        $this->upload($this->csv($this->row()))->assertConflict()->assertJsonPath('import.id', $id);

        $this->travel(2)->hours();
        $this->import($this->row());
    }

    public function test_progress_is_private_to_each_reader(): void
    {
        $this->import($this->row());

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/user/goodreads-imports/latest')->assertOk()->assertExactJson(['import' => null]);
    }

    public function test_unknown_book_comes_from_amazon_without_duplicating_one_we_have(): void
    {
        $existing = Book::factory()->create(['title' => 'Edição de bolso', 'isbn' => '0451524934']);
        $this->mockAmazonProvider($this->getDefaultMockBooks());

        $this->import($this->row(['Title' => '1984', 'Author' => 'Orwell, George', 'ISBN13' => '', 'ISBN' => '']));

        $this->assertSame($existing->id, $this->user->books()->sole()->id);

        $this->import($this->row(['Title' => 'O Senhor dos Anéis: A Sociedade do Anel (O Senhor dos Anéis, #1)', 'Author' => 'J.R.R. Tolkien', 'ISBN13' => '', 'ISBN' => '']));

        $book = Book::where('isbn', '9788595084742')->sole();
        $this->assertSame(['HarperCollins', 'pt-BR', '2019-11-25', 'B08N5WRWNW'], [$book->publisher, $book->language, $book->published_date->format('Y-m-d'), $book->amazon_asin]);
        $this->assertSame(2, $this->user->books()->count());
    }

    public function test_first_result_is_not_taken_when_it_is_another_book(): void
    {
        $this->fakeGoogle(['Vidas secas' => [
            $this->volume('Estética da Ausência em Vidas Secas', 'Augusto Vasconcelos Neto', '9786500000009'),
            $this->volume('Vidas secas em quadrinhos', 'Graciliano Ramos', '9786559313747'),
            $this->volume('Vidas secas', 'Graciliano Ramos', '9789580471448', 'es'),
            $this->volume('Vidas Secas', 'Graciliano Ramos', '9786555617924', 'pt-BR', ['publisher' => 'Novo Século', 'publishedDate' => '2024']),
        ]]);

        $this->import($this->row(['Title' => 'Vidas secas', 'Author' => 'Graciliano Ramos', 'ISBN' => '', 'ISBN13' => '']));

        $book = $this->user->books()->sole();
        $this->assertSame(['9786555617924', 'Novo Século', '2024-01-01', 'g9786555617924'], [$book->isbn, $book->publisher, $book->published_date->format('Y-m-d'), $book->google_id]);
    }

    public function test_isbn_of_another_book_is_not_trusted(): void
    {
        // Real case: this number, given for Verity, belongs to a book on economics
        $this->fakeGoogle([
            'isbn:' => [$this->volume('Apelo à Razão', 'Fabio Giambiagi', '9788501114938')],
            'Verity' => [$this->volume('Verity', 'Colleen Hoover', '9788501119667')],
        ]);

        $this->import($this->row(['Title' => 'Verity', 'Author' => 'Colleen Hoover', 'ISBN' => '', 'ISBN13' => '9788501114938']));

        $this->assertSame('9788501119667', $this->user->books()->sole()->isbn);
    }

    public function test_what_google_leaves_out_comes_from_the_row(): void
    {
        // Real answers: nothing by ISBN, no author, and the play without its article
        $this->fakeGoogle([
            'intitle:"Cidade de Deus"' => [['title' => 'Cidade de Deus', 'authors' => ['Paulo Lins'], 'language' => 'pt-BR', 'industryIdentifiers' => [['type' => 'OTHER', 'identifier' => 'UOM:39015']]]],
            '9788579624193' => [['authors' => null] + $this->volume('Feliz ano velho', '', '9788579624193')],
            'intitle:"Auto da Compadecida"' => [$this->volume('Auto da compadecida', 'Ariano Suassuna', '9788520942833')],
            '9788501114938' => [$this->volume('Apelo à razão', 'Fulano', '9788501114938')],
            'intitle:"Verity"' => [['industryIdentifiers' => [['type' => 'OTHER', 'identifier' => 'x']]] + $this->volume('Verity', 'Colleen Hoover', '')],
        ]);

        $this->import(
            $this->row(['Title' => 'Cidade de Deus', 'Author' => 'Paulo Lins', 'ISBN13' => '9788535902808']),
            $this->row(['Title' => 'Feliz Ano Velho', 'Author' => 'Marcelo Rubens Paiva', 'ISBN13' => '9788579624193']),
            $this->row(['Title' => 'O Auto da Compadecida', 'Author' => 'Ariano Suassuna', 'ISBN' => '', 'ISBN13' => '']),
            $this->row(['Title' => 'Verity', 'Author' => 'Colleen Hoover', 'ISBN13' => '9788501114938']),
        );

        $this->assertSame([
            ['Auto da compadecida', 'Ariano Suassuna', '9788520942833'],
            ['Cidade de Deus', 'Paulo Lins', '9788535902808'],
            ['Feliz ano velho', 'Marcelo Rubens Paiva', '9788579624193'],
            ['Verity', 'Colleen Hoover', null], // the ISBN is another book's, and would bring its cover
        ], $this->user->books()->get()->sortBy('title')->values()->map(fn (Book $book) => [$book->title, $book->authors, $book->isbn])->all());
    }

    public function test_brazilian_edition_wins_over_the_one_from_portugal(): void
    {
        $portuguese = $this->volume('Torto Arado (Prémio LeYa 2018)', 'Itamar Vieira Junior', '9789896605858');
        $brazilian = [...$this->volume('Torto Arado', 'Itamar Vieira Junior', '9786580309313'), 'imageLinks' => ['thumbnail' => 'https://example.com/torto-arado.jpg']];
        $row = $this->row(['Title' => 'Torto Arado', 'Author' => 'Itamar Vieira Junior', 'ISBN' => '', 'ISBN13' => '']);

        // As in the real answers: Google only gives the Brazilian one by ISBN, and Open Library knows which
        Http::swap(new HttpFactory);
        Http::fake(fn (Request $request) => match (true) {
            str_contains($request->url(), 'openlibrary.org') => Http::response(['docs' => [['author_name' => ['Itamar Vieira Junior'], 'isbn' => ['9789896605858', '6580309318', '9786580309313']]]]),
            str_contains($request['q'] ?? '', '9786580309313') => Http::response(['items' => [['id' => 'br', 'volumeInfo' => $brazilian]]]),
            str_contains($request['q'] ?? '', 'intitle') => Http::response(['items' => [['id' => 'pt', 'volumeInfo' => $portuguese]]]),
            default => Http::response(['totalItems' => 0]),
        });

        $this->import($row);
        $this->assertSame('9786580309313', $this->user->books()->sole()->isbn);

        // The same when only the Portuguese one is in our catalogue; on the reader's own shelf, it stays
        Book::where('isbn', '9786580309313')->delete();
        $ours = Book::factory()->create(['title' => 'Torto Arado', 'authors' => 'Itamar Vieira Junior', 'isbn' => '9789896605858', 'language' => 'pt-BR', 'format' => 'paperback']);
        $this->import($row);
        $this->assertSame('9786580309313', $this->user->books()->sole()->isbn);

        $this->user->books()->sync([$ours->id]);
        $this->import($row);
        $this->assertSame('9789896605858', $this->user->books()->sole()->isbn);

        // Search: one row, with the one readers have; without readers, with the Brazilian one
        $found = fn () => array_column($this->getJson('/books?search='.urlencode('Torto arado Itamar Vieira Junior'))->json('data'), 'isbn');
        $this->assertSame(['9789896605858'], $found());
        $this->user->books()->detach();
        $this->assertSame(['9786580309313'], $found());
    }

    public function test_portuguese_edition_stays_when_it_is_the_readers_or_the_only_one(): void
    {
        $volume = $this->volume('Duna', 'Frank Herbert', '9789897830754');
        $this->fakeGoogle(['intitle' => [$volume], '9789897830754' => [$volume]]);

        $this->import($this->row(['Title' => 'Duna', 'Author' => 'Frank Herbert', 'ISBN' => '', 'ISBN13' => '']));
        $this->assertSame('9789897830754', $this->user->books()->sole()->isbn);

        Http::swap(new HttpFactory);
        Http::fake();
        $this->import($this->row(['Title' => 'Duna', 'Author' => 'Frank Herbert', 'ISBN' => '', 'ISBN13' => '9789897830754']));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'openlibrary'));
    }

    public function test_isbn_of_the_file_decides_the_edition(): void
    {
        $this->fakeGoogle(['intitle:"Crime e Castigo"' => [$this->volume('Crime e castigo', 'Fyodor Dostoyevsky', '9789721005457', 'pt-BR', ['publisher' => 'Europa-América', 'pageCount' => 500, 'description' => 'Raskólnikov'])]]);

        $this->import($this->row(['Title' => 'Crime e Castigo', 'Author' => 'Fyodor Dostoevsky', 'ISBN13' => '9788573266467']));

        $book = $this->user->books()->sole();
        $this->assertSame(['9788573266467', null, null, null], [$book->isbn, $book->description, $book->publisher, $book->page_count]);
    }

    public function test_catalogue_book_must_have_the_same_title_and_author(): void
    {
        $sequel = Book::factory()->create(['title' => 'Messias de Duna', 'authors' => 'Frank Herbert', 'isbn' => '9788576572381']);
        $comic = Book::factory()->create(['title' => 'Duna', 'authors' => 'Outra Pessoa', 'isbn' => null]);
        $book = Book::factory()->create(['title' => 'DUNA', 'authors' => 'Herbert, Frank', 'isbn' => '857657313X']);
        $row = $this->row(['Title' => 'Duna (Crônicas de Duna, #1)', 'Author' => 'Frank Herbert', 'ISBN' => '', 'ISBN13' => '']);

        $this->import($row);
        $this->assertSame($book->id, $this->user->books()->sole()->id);

        // The 13-digit form of the ISBN-10 we have
        $this->user->books()->detach();
        $this->import([...$row, 'Title' => 'Duna: primeira trilogia', 'Author' => 'Herbert', 'ISBN13' => '9788576573135']);
        $this->assertSame($book->id, $this->user->books()->sole()->id);

        // Without an author, "Duna" could be either
        $this->user->books()->detach();
        $this->import([...$row, 'Author' => '']);
        $this->assertNotContains($this->user->books()->sole()->id, [$sequel->id, $comic->id, $book->id]);
    }

    public function test_says_which_books_came_in_beside_another_edition(): void
    {
        $pocket = Book::factory()->create(['title' => 'Dom Casmurro', 'authors' => 'Machado de Assis', 'isbn' => '9788594318602', 'work_id' => $this->book->work_id]);
        $this->user->books()->attach($this->book->id, ['added_at' => now()]);

        $this->import($this->row(['ISBN' => '', 'ISBN13' => '9788594318602']), $this->row());

        $this->assertTrue($this->user->books()->where('books.id', $pocket->id)->exists());
        $this->getJson('/user/goodreads-imports/latest')
            ->assertJson(['import' => ['imported' => 1, 'skipped' => 1, 'failed' => 0, 'other_editions' => ['Dom Casmurro']]]);
    }

    public function test_another_edition_on_the_shelf_is_not_added_twice(): void
    {
        $old = Book::factory()->create(['title' => 'Duna', 'authors' => 'Frank Herbert', 'isbn' => '9780441172719', 'language' => 'en']);
        Book::factory()->create(['title' => 'Duna', 'authors' => 'Frank Herbert', 'isbn' => '9788576573135', 'language' => 'pt-BR']);
        $this->user->books()->attach($old->id, ['added_at' => now(), 'reading_status' => 'read']);

        $this->import($this->row(['Title' => 'Duna', 'Author' => 'Frank Herbert', 'ISBN' => '', 'ISBN13' => '']));

        $this->assertSame($old->id, $this->user->books()->sole()->id);
        $this->assertSame(1, GoodReadsImport::sole()->skipped);
    }

    public function test_asin_is_kept_as_an_asin(): void
    {
        $kindle = Book::factory()->withAsin()->create(['title' => 'Não olhe!', 'authors' => 'FML Pepper', 'isbn' => null, 'amazon_asin' => 'B00FFIVIPS']);

        $this->import($this->row(['Title' => 'Não olhe! (Não pare! Livro 2)', 'Author' => 'FML Pepper', 'ISBN' => '="B00FFIVIPS"', 'ISBN13' => '']));
        $this->assertSame($kindle->id, $this->user->books()->sole()->id);

        $this->user->books()->detach();
        $this->import($this->row(['Title' => 'Love in The Dark', 'Author' => 'Ellie Morgan', 'ISBN' => 'B0CSHS5FM9', 'ISBN13' => '']));
        $book = $this->user->books()->sole();
        $this->assertSame([null, 'B0CSHS5FM9', 'completed'], [$book->isbn, $book->amazon_asin, $book->asin_status]);

        // The number without its letters is what used to be searched
        Http::assertNotSent(fn (Request $request) => str_contains($request['q'] ?? '', 'isbn:'));
    }

    public function test_file_from_skoob_library_exporter(): void
    {
        $this->fakeGoogle([
            '9786580309320' => [$this->volume('Torto arado', 'Itamar Vieira Junior', '9786580309320')],
            '9788576573135' => [$this->volume('Duna', 'Frank Herbert', '9788576573135')],
            '9788554517793' => [$this->volume('O avesso da pele – Vencedor Jabuti 2021', 'Jeferson Tenório', '9788554517793')],
            'intitle:"Vidas secas"' => [$this->volume('Vidas secas', 'Graciliano Ramos', '9786555617924')],
        ]);

        $this->upload(file_get_contents(base_path('tests/Fixtures/skoob-rhobernardi.csv')))->assertAccepted();

        $this->assertSame([5, 0], [GoodReadsImport::sole()->imported, GoodReadsImport::sole()->failed]);
        $shelf = $this->user->books()->get()->mapWithKeys(fn (Book $book) => [$book->title => [$book->authors, $book->pivot->reading_status, $book->pivot->read_at?->format('Y-m-d')]])->all();
        $this->assertEquals([
            'Torto arado' => ['Itamar Vieira Junior', 'read', '2023-03-09'],
            'Vidas secas' => ['Graciliano Ramos', 'read', '2021-11-30'],
            'Duna' => ['Frank Herbert', 'want_to_read', null],
            'O avesso da pele – Vencedor Jabuti 2021' => ['Jeferson Tenório', 'reading', null],
            'Conto só do Kindle' => [null, 'read', '2024-01-15'],
        ], $shelf);
        $this->assertSame([3, 4, 5], Review::orderBy('rating')->pluck('rating')->all());
    }

    public function test_file_from_arturcp_skoob_exporter(): void
    {
        $this->fakeGoogle([
            '9786580309320' => [$this->volume('Torto arado', 'Itamar Vieira Junior', '9786580309320')],
            'hora da estrela' => [$this->volume('A hora da estrela', 'Clarice Lispector', '9786555950236')],
        ]);

        $this->upload(file_get_contents(base_path('tests/Fixtures/skoob-arturcp.csv')))->assertAccepted();

        $shelf = $this->user->books()->get()->mapWithKeys(fn (Book $book) => [$book->title => [$book->isbn, $book->publisher, $book->pivot->reading_status]])->all();
        $this->assertEquals([
            'Torto arado' => ['9786580309320', null, 'read'],
            // This exporter has no shelf column, but nobody rates a book they still want to read
            'A hora da estrela' => ['9786555950236', null, 'read'],
            'Cordel do vento' => [null, 'Edição do autor', 'want_to_read'],
        ], $shelf);
    }

    public function test_api_that_does_not_answer_is_asked_again_later(): void
    {
        Queue::fake();
        $unknown = ['ISBN' => '', 'ISBN13' => ''];
        $this->import(
            $this->row(['Title' => 'Vidas secas', 'Author' => 'Graciliano Ramos', ...$unknown]),
            $this->row(['Title' => '']),
            $this->row(),
            $this->row(['Title' => 'Raro', 'Author' => 'Alguém', ...$unknown]),
        );
        $lastJob = fn () => Queue::pushed(ImportGoodReadsBooks::class)->last();
        $run = function (callable $google) use ($lastJob): void {
            Http::swap(new HttpFactory);
            Http::fake($google);
            $lastJob()->handle(app(GoodReadsImportService::class));
        };

        $run(fn () => Http::response([], 429));

        $this->getJson('/user/goodreads-imports/latest')
            ->assertJsonPath('import.processed', 2)->assertJsonPath('import.waiting', 2)->assertJsonPath('import.active', true)
            ->assertJsonPath('import.failed_titles', ['#3'])->assertJsonMissingPath('import.postponed');
        $this->assertSame([1, 2], [$lastJob()->round, $lastJob()->left]);
        $this->assertEqualsWithDelta(120, now()->diffInSeconds($lastJob()->delay), 2);

        // Two minutes later one of them is found
        $volume = $this->volume('Vidas secas', 'Graciliano Ramos', '9786555617924');
        $run(fn (Request $request) => str_contains($request['q'] ?? '', 'Vidas secas') ? Http::response(['items' => [['id' => 'g1', 'volumeInfo' => $volume]]]) : Http::response([], 503));

        $this->assertSame('9786555617924', Book::where('title', 'Vidas secas')->sole()->isbn);
        $this->assertSame([1, 2, 1], [GoodReadsImport::sole()->waiting, $lastJob()->round, $lastJob()->left]);

        // On the last round, a book that still could not be looked up comes from the file
        $run(fn () => Http::failedConnection());

        $import = GoodReadsImport::sole();
        $this->assertSame([4, 3, 1, 0, null], [$import->processed, $import->imported, $import->failed, $import->waiting, $import->rows]);
        $this->assertEqualsCanonicalizing(['Dom Casmurro', 'Vidas secas', 'Raro'], $this->user->books()->pluck('title')->all());
        Queue::assertPushedTimes(ImportGoodReadsBooks::class, 3);
    }

    /**
     * Runs the newest job against a Google that answers the queries in $volumes and, past $quota
     * queries, says that the day is over, until the import ends or waits for something
     */
    private function runJobs(array $volumes, int $quota = PHP_INT_MAX, array $openLibrary = []): ImportGoodReadsBooks
    {
        $asked = 0;
        Http::swap(new HttpFactory);
        Http::fake(function (Request $request) use ($volumes, $quota, $openLibrary, &$asked) {
            if (! str_contains($request->url(), 'googleapis.com')) {
                return Http::response(['docs' => $openLibrary]);
            }
            if (++$asked > $quota) {
                return Http::response(['error' => ['message' => "Quota exceeded for quota metric 'Queries' and limit 'Queries per day'"]], 429);
            }
            foreach ($volumes as $query => $volume) {
                if (str_contains($request['q'], $query)) {
                    return Http::response(['items' => [['id' => 'g'.md5($query), 'volumeInfo' => $volume]]]);
                }
            }

            return Http::response(['totalItems' => 0]);
        });

        do {
            $job = Queue::pushed(ImportGoodReadsBooks::class)->last();
            $job->handle(app(GoodReadsImportService::class));
            $next = Queue::pushed(ImportGoodReadsBooks::class)->last();
        } while ($next !== $job && ! $next->delay);

        return $next;
    }

    public function test_import_waits_for_the_daily_limit_without_giving_up_on_any_book(): void
    {
        Queue::fake();
        $this->travelTo('2027-01-15 20:00:00 UTC');
        $unknown = ['ISBN' => '', 'ISBN13' => '', 'My Rating' => '4'];
        $volumes = [
            'Vidas secas' => $this->volume('Vidas secas', 'Graciliano Ramos', '9786555617924'),
            'Verity' => $this->volume('Verity', 'Colleen Hoover', '9788501117847'),
            'Angústia' => $this->volume('Angústia', 'Graciliano Ramos', '9788501114785'),
        ];
        $this->import(
            $this->row(['Title' => 'Vidas secas', 'Author' => 'Graciliano Ramos', ...$unknown]),
            $this->row(['Title' => 'Verity', 'Author' => 'Colleen Hoover', ...$unknown]),
            $this->row(['Title' => 'Angústia', 'Author' => 'Graciliano Ramos', ...$unknown]),
            $this->row(),
        );

        // One query, and the day is over. The book of our catalogue does not need Google
        $job = $this->runJobs($volumes, 1);
        $this->assertEqualsCanonicalizing(['Vidas secas', 'Dom Casmurro'], $this->user->books()->pluck('title')->all());
        $this->assertSame([1, 2, '2027-01-16 08:10:00'], [$job->round, $job->left, $job->delay->format('Y-m-d H:i:s')]);
        $this->getJson('/user/goodreads-imports/latest')->assertJson(['import' => ['processed' => 2, 'waiting' => 2, 'failed' => 0, 'paused' => true, 'active' => true]]);
        $this->assertSame(2, Book::count());

        // Three days with no luck do not use up the tries
        foreach ([16, 17, 18] as $day) {
            $this->travelTo("2027-01-{$day} 08:11:00 UTC");
            $this->getJson('/user/goodreads-imports/latest')->assertJson(['import' => ['paused' => false, 'active' => true]]);
            $job = $this->runJobs($volumes, 0);
            $this->assertSame([1, 2, $day + 1], [$job->round, $job->left, $job->delay->day]);
        }
        $this->assertSame([2, 0], [Book::count(), GoodReadsImport::sole()->failed]);

        $this->travelTo('2027-01-19 08:11:00 UTC');
        $this->runJobs($volumes);
        $this->getJson('/user/goodreads-imports/latest')->assertJson(['import' => ['imported' => 4, 'failed' => 0, 'waiting' => 0, 'paused' => false, 'active' => false]]);
        $this->assertEqualsCanonicalizing(['9786555617924', '9788535910667', '9788501117847', '9788501114785'], $this->user->books()->pluck('isbn')->all());
        $this->assertSame(3, Review::count());
    }

    public function test_daily_limit_does_not_leave_the_edition_from_portugal(): void
    {
        Queue::fake();
        $this->import($this->row(['Title' => 'Duna', 'Author' => 'Frank Herbert', 'ISBN' => '', 'ISBN13' => '']));
        $volumes = ['intitle' => $this->volume('Duna', 'Frank Herbert', '9789897830754')];

        $works = [['author_name' => ['Frank Herbert'], 'isbn' => ['9788576573135']]];

        $this->runJobs($volumes, 1, $works);

        // The query that was left found only this edition, and nobody could ask for the other
        $this->assertSame([0, 0, 1], [$this->user->books()->count(), Book::where('title', 'Duna')->count(), GoodReadsImport::sole()->waiting]);

        $this->travel(1)->days();
        $this->runJobs(['isbn:9788576573135' => $this->volume('Duna', 'Frank Herbert', '9788576573135'), ...$volumes], openLibrary: $works);
        $this->assertSame('9788576573135', $this->user->books()->sole()->isbn);
    }

    public function test_after_a_week_the_import_ends_with_what_it_has(): void
    {
        Queue::fake();
        $this->import($this->row(['Title' => 'Raro', 'Author' => 'Alguém', 'ISBN' => '', 'ISBN13' => '']));
        $this->runJobs([], 0);
        $this->travel(5)->minutes();
        $this->paste('Raríssimo - Alguém')->assertAccepted();
        $this->runJobs([], 0);

        $this->travel(8)->days();
        foreach (Queue::pushed(ImportGoodReadsBooks::class)->filter(fn (ImportGoodReadsBooks $job) => $job->delay)->all() as $job) {
            Queue::fake();
            dispatch($job->delay(null));
            $this->runJobs([], 0); // postponed, as in any failure
            $this->runJobs([], 0);
        }

        $this->assertSame(['Raro'], $this->user->books()->pluck('title')->all());
        $this->assertSame([[0, null], [1, ['Raríssimo - Alguém']]], GoodReadsImport::all()->map(fn (GoodReadsImport $import) => [$import->failed, $import->failed_titles])->all());
    }

    public function test_another_import_may_start_while_one_waits_for_tomorrow(): void
    {
        Queue::fake();
        $this->travelTo('2027-01-15 20:00:00 UTC');
        $duna = $this->volume('Duna', 'Frank Herbert', '9788576573135');
        $first = $this->import($this->row(['Title' => 'Duna', 'Author' => 'Frank Herbert', 'ISBN' => '', 'ISBN13' => '', 'My Rating' => '5']))->json('import.id');
        $waiting = $this->runJobs([], 0);
        $latest = fn () => $this->getJson('/user/goodreads-imports/latest')->json('import');

        $second = $this->paste("Duna - Frank Herbert\nDom Casmurro - Machado de Assis\nNinguém conhece - Ninguém", 'read')->assertAccepted()->json('import.id');
        $this->assertSame([$second, 'read', false], [$latest()['id'], $latest()['reading_status'], $latest()['paused']]);
        $this->upload($this->csv($this->row()))->assertConflict();

        // The day turns with both waiting, and each one goes on
        $this->runJobs([], 0);
        $this->travelTo('2027-01-16 08:11:00 UTC');
        $this->runJobs(['Duna' => $duna]);
        $this->assertSame([$first, true, false], [$latest()['id'], $latest()['active'], $latest()['paused']]);
        $waiting->handle(app(GoodReadsImportService::class));

        // Both ended: one is shown, and once it is seen, the other
        $this->assertSame([$second, 2, ['Ninguém conhece - Ninguém'], false], [$latest()['id'], $latest()['imported'], $latest()['failed_titles'], $latest()['active']]);
        $this->postJson("/user/goodreads-imports/{$second}/seen")->assertNoContent();
        $this->assertSame([$first, 0, 1, 0], [$latest()['id'], $latest()['imported'], $latest()['skipped'], $latest()['failed']]);
        $this->assertSame([2, 5], [$this->user->books()->count(), Review::sole()->rating]);

        Sanctum::actingAs(User::factory()->create());
        $this->postJson("/user/goodreads-imports/{$first}/seen")->assertNotFound();
        Sanctum::actingAs($this->user);
        $this->postJson("/user/goodreads-imports/{$first}/seen")->assertNoContent();
        $this->assertNull($latest());
    }

    public function test_amazon_refusal_is_not_retried_and_a_limit_is(): void
    {
        config(['services.amazon.creators_api.enabled' => true]);
        $this->mock(AmazonOAuthTokenManager::class, function ($mock) {
            $mock->shouldReceive('hasCredentials')->andReturn(true);
            $mock->shouldReceive('getAccessToken')->andReturn('token');
        });
        $search = function (int $status, array $body): array {
            Http::swap(new HttpFactory);
            Http::fake(['creatorsapi.amazon/*' => Http::response($body, $status)]);
            Cache::forget('amazon_creators_last_request'); // one search per second

            return app(AmazonCreatorsProvider::class)->search('Vidas secas', ['pages' => 1]);
        };

        $this->assertTrue($search(429, [])['retry']);
        $this->assertTrue($search(500, [])['retry']);
        $this->assertFalse($search(404, ['type' => 'ResourceNotFoundException', 'message' => 'No results found for your search request'])['retry']);
        $this->assertFalse($search(200, ['errors' => [['code' => 'NoResults', 'message' => 'No results found for your request.']]])['retry']);
        $this->assertFalse($search(403, ['message' => 'Your account does not currently meet the eligibility requirements.'])['retry']);

        // Refused a moment ago: not even asked
        $this->assertFalse($search(200, [])['success']);
        Http::assertNothingSent();
    }

    public function test_feed_gets_one_activity_per_import(): void
    {
        $other = Book::factory()->create(['isbn' => '9788535914849']);
        $this->import($this->row(['My Rating' => '5']), $this->row(['Title' => $other->title, 'ISBN13' => '9788535914849', 'My Rating' => '4']));

        $activity = Activity::sole();
        $this->assertSame(['books_imported', ['count' => 2], $this->user->id], [$activity->type, $activity->metadata, $activity->user_id]);
        $this->assertSame(2, Review::where('visibility_level', 'public')->count());

        // Nothing new, nothing to tell
        $this->import($this->row());
        $this->assertSame(1, Activity::count());

        // A second import on the same day adds up, and other books still show up as usual
        $this->import($this->row(['Title' => 'Raro', 'ISBN' => '', 'ISBN13' => '']));
        $this->user->books()->attach(Book::factory()->create()->id, ['added_at' => now()]);

        $groups = collect($this->getJson('/feeds')->assertOk()->json('grouped'))->pluck('count', 'type')->all();
        $this->assertEquals(['books_imported' => 3, 'book_added' => 1], $groups);
    }

    public function test_book_nobody_knows_is_created_from_the_row(): void
    {
        $this->fakeGoogle(['Cordel' => [$this->volume('Outro cordel', 'Alguém', '9786555617924')]]);

        $this->import(
            $this->row(['Title' => 'Cordel do vento', 'Subtitle' => 'Versos', 'Author' => 'Zé da Feira', 'ISBN' => '', 'ISBN13' => '9786500000009', 'Publisher' => 'Edição do autor', 'Year Published' => '1998', 'Number of Pages' => '48', 'My Rating' => '5']),
            $this->row(['Title' => 'Sem dados', 'Author' => 'Zé da Feira', 'ISBN' => '', 'ISBN13' => '', 'Year Published' => '0', 'Number of Pages' => '']),
        )->assertJsonPath('import.total', 2);

        $this->assertSame([2, 0], [GoodReadsImport::sole()->imported, GoodReadsImport::sole()->failed]);
        $book = Book::where('title', 'Cordel do vento')->sole();
        $this->assertSame(
            ['Versos', 'Zé da Feira', '9786500000009', 'Edição do autor', '1998-01-01', 48],
            [$book->subtitle, $book->authors, $book->isbn, $book->publisher, $book->published_date->format('Y-m-d'), $book->page_count],
        );
        $this->assertSame(5, Review::sole()->rating);
        $empty = Book::where('title', 'Sem dados')->sole();
        $this->assertSame([null, null, null], [$empty->isbn, $empty->published_date, $empty->page_count]);
    }

    public function test_bom_windows_charset_short_and_blank_lines_are_accepted(): void
    {
        $this->book->update(['title' => 'Memórias Póstumas', 'isbn' => null]);

        $this->upload("\xEF\xBB\xBFTitle,Author,Exclusive Shelf\n\nMemórias Póstumas,Machado de Assis\n")->assertAccepted();
        $this->assertSame('want_to_read', $this->user->books()->sole()->pivot->reading_status);

        $this->user->books()->detach();

        $this->upload(mb_convert_encoding("Title,Author,Exclusive Shelf\nMemórias Póstumas,Machado de Assis,read\n", 'Windows-1252', 'UTF-8'))->assertAccepted();
        $this->assertSame('read', $this->user->books()->sole()->pivot->reading_status);
    }

    public function test_file_without_the_required_columns_is_refused(): void
    {
        $this->upload("Nome,Autor\nDom Casmurro,Machado\n")->assertUnprocessable();

        $this->assertDatabaseCount('goodreads_imports', 0);
    }

    public function test_a_note_on_the_edition_does_not_hide_the_book(): void
    {
        $other = fn (string $title, string $isbn, string $subtitle = '') => $this->volume($title, 'Robert T. Kiyosaki', $isbn, 'pt-BR', ['subtitle' => $subtitle]);
        $others = [$other('Pai Rico, Pai Pobre: Guia para Investir', '9788550813615'), $other('Pai Rico, Pai Pobre Para Jovens', '9788550815329', 'Edição Revista')];
        $this->fakeGoogle(['intitle:"Pai Rico Pai Pobre"' => [...$others, $other('Pai Rico, Pai Pobre - Edição de 20 anos atualizada e ampliada', '9788550801483', 'O que os ricos ensinam')]]);

        $known = Book::count();

        // From Google, and then from our catalogue
        foreach (['Google', 'ours'] as $_) {
            $this->paste('Pai Rico Pai Pobre - Robert Kiyosaki')->assertAccepted();
            $this->getJson('/user/goodreads-imports/latest')->assertJson(['import' => ['imported' => 1, 'failed' => 0]]);
            $this->assertSame('9788550801483', $this->user->books()->sole()->isbn);
            $this->assertSame($known + 1, Book::count());
            $this->user->books()->detach();
            $this->fakeGoogle([]);
        }

        $this->assertFalse(BookMatcher::sameTitle('Pai Rico Pai Pobre', $others[0]['title']));
        $this->assertFalse(BookMatcher::sameTitle('Pai Rico Pai Pobre', $others[1]['title'], 'Edição Revista'));
        $this->assertFalse(BookMatcher::sameTitle('Duna', 'Duna: Messias - edição de luxo'));
    }
}
