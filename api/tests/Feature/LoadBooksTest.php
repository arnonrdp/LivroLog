<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Review;
use App\Models\User;
use App\Services\GoodReadsImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LoadBooksTest extends TestCase
{
    use RefreshDatabase;

    private const DUNE = ['title' => 'Duna', 'authors' => 'Frank Herbert', 'language' => 'pt-BR', 'isbn' => '9788576573135', 'source' => 'openlibrary', 'source_id' => 'OL1M'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.amazon.creators_api.enabled' => false, 'services.amazon.pa_api_key' => null]);
    }

    private function load(array $rows, bool $write = true, string $batch = 'test'): string
    {
        $file = tempnam(sys_get_temp_dir(), 'load');
        file_put_contents($file, implode("\n", array_map(json_encode(...), $rows)));

        $this->withoutMockingConsoleOutput()->artisan('books:load', ['file' => $file, '--batch' => $batch, '--write' => $write]);
        unlink($file);

        return \Artisan::output();
    }

    private function google(array $volumeInfo): void
    {
        Http::fake([
            'www.googleapis.com/*' => Http::response(['items' => [['id' => 'ebook', 'volumeInfo' => $volumeInfo + ['industryIdentifiers' => [['type' => 'ISBN_13', 'identifier' => self::DUNE['isbn']]]]]]]),
            '*' => Http::response('', 404),
        ]);
    }

    public function test_only_simulates_unless_told_to_write(): void
    {
        Http::fake();

        $this->assertStringContainsString('1 would be created, 0 refused', $this->load([self::DUNE], write: false));
        $this->assertSame(0, Book::count());

        $this->load([[...self::DUNE, 'source_work_id' => 'OL1W']]);

        $book = Book::sole();
        $this->assertSame(['857657313X', 'completed', 'openlibrary', 'OL1M', 'OL1W', 'test'], [$book->amazon_asin, $book->asin_status, $book->source, $book->source_id, $book->source_work_id, $book->batch]);
        $this->assertNotNull($book->loaded_at);
        Http::assertNothingSent(); // Neither Amazon nor Google
    }

    public function test_refuses_what_has_no_print_asin_or_is_already_there(): void
    {
        Http::fake();
        $housemaid = Book::factory()->create(['title' => 'The Housemaid', 'authors' => 'Freida McFadden', 'isbn' => '9781538742570', 'language' => 'en']);

        $output = $this->load([
            [...self::DUNE, 'isbn' => '9791234567896'],
            [...self::DUNE, 'isbn' => '9788576573136'],
            ['title' => 'A empregada', 'other_titles' => ['The Housemaid'], 'authors' => 'Freida McFadden', 'isbn' => '9786555655063'] + self::DUNE,
            self::DUNE,
            [...self::DUNE, 'title' => 'Another one'],
            [...self::DUNE, 'isbn' => '9788576570011'],
            // The same work may have an edition in each language
            [...self::DUNE, 'title' => 'Dune', 'other_titles' => ['Duna'], 'language' => 'en', 'isbn' => '9780441013593'],
        ]);

        $this->assertStringContainsString('2 created, 5 refused', $output);
        $this->assertStringContainsString('A empregada: already there as "The Housemaid"', $output);
        $this->assertStringContainsString('Another one: same ISBN or ASIN as "Duna"', $output);
        $this->assertEquals($housemaid->updated_at, $housemaid->fresh()->updated_at);
    }

    public function test_leaves_out_a_synopsis_in_another_language(): void
    {
        Http::fake();

        $this->load([[...self::DUNE, 'description' => 'On the desert planet, a young man and his mother fight for the spice that everyone is after.']]);

        $this->assertNull(Book::sole()->description);
    }

    public function test_undo_keeps_what_readers_use(): void
    {
        Http::fake();
        $this->load([self::DUNE, [...self::DUNE, 'title' => 'Torto arado', 'authors' => 'Itamar Vieira Junior', 'isbn' => '9786580309313'], [...self::DUNE, 'title' => 'Verity', 'authors' => 'Colleen Hoover', 'isbn' => '9788501117847']]);
        $this->load([[...self::DUNE, 'title' => 'Sapiens', 'authors' => 'Yuval Noah Harari', 'isbn' => '9788525432186']], batch: 'other');
        $user = User::factory()->create();
        $user->books()->attach(Book::firstWhere('title', 'Duna')->id, ['added_at' => now()]);
        Review::factory()->create(['user_id' => $user->id, 'book_id' => Book::firstWhere('title', 'Verity')->id]);

        $this->artisan('books:unload', ['batch' => 'test']);
        $this->assertSame(4, Book::count());

        $this->artisan('books:unload', ['batch' => 'test', '--write' => true]);
        $this->assertEqualsCanonicalizing(['Duna', 'Verity', 'Sapiens'], Book::pluck('title')->all());
        $this->assertSame(1, $user->books()->count());
    }

    public function test_a_loaded_book_is_left_out_of_lists_until_someone_uses_it(): void
    {
        Http::fake();
        $this->load([self::DUNE]);
        $book = Book::sole();
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $this->assertSame(0, $this->getJson('/books')->assertOk()->json('meta.total'));
        $this->assertSame(0, $this->getJson('/admin/books')->json('meta.total'));
        $this->assertSame(1, $this->getJson('/admin/books?filter=Duna')->json('meta.total'));
        $this->assertStringNotContainsString($book->id, $this->get('/sitemap-1.xml')->getContent());

        User::factory()->create()->books()->attach($book->id, ['added_at' => now()]);
        Cache::flush();

        $this->assertSame(1, $this->getJson('/books')->json('meta.total'));
        $this->assertSame(1, $this->getJson('/admin/books')->json('meta.total'));
        $this->assertStringContainsString($book->id, $this->get('/sitemap-1.xml')->getContent());
    }

    public function test_an_import_completes_the_book_it_finds_in_the_catalogue(): void
    {
        $this->google(['title' => 'Duna', 'authors' => ['Frank Herbert'], 'language' => 'pt-BR', 'description' => 'Arrakis.', 'publisher' => 'Outra', 'imageLinks' => ['thumbnail' => 'https://books.google.com/x']]);
        $this->load([[...self::DUNE, 'publisher' => 'Aleph', 'thumbnail' => 'https://covers.openlibrary.org/b/id/1-L.jpg']]);

        foreach (User::factory()->count(2)->create() as $user) {
            $this->assertSame('imported', app(GoodReadsImportService::class)->importRow($user, ['Title' => 'Duna', 'Author' => 'Frank Herbert', 'ISBN13' => '9788576573135']));
        }

        $book = Book::sole();
        $this->assertSame(['Arrakis.', 'https://covers.openlibrary.org/b/id/1-L.jpg', 'Aleph'], [$book->description, $book->thumbnail, $book->publisher]);
        Http::assertSentCount(1); // The second reader finds it complete
    }

    public function test_a_synopsis_in_another_language_or_of_another_book_is_not_taken(): void
    {
        $this->google(['title' => 'Duna', 'authors' => ['Frank Herbert'], 'language' => 'es', 'description' => 'Un planeta.']);
        $this->load([self::DUNE]);
        $reader = User::factory()->create();
        Sanctum::actingAs($reader);

        $this->postJson('/user/books', ['book_id' => Book::sole()->id])->assertCreated();

        $this->assertNull(Book::sole()->description);
        $this->assertNotNull(Book::sole()->enriched_at);
    }

    public function test_a_search_completes_the_book_with_what_it_brought(): void
    {
        $this->google(['title' => 'Duna', 'authors' => ['Frank Herbert'], 'language' => 'pt-BR', 'description' => 'Arrakis.', 'imageLinks' => ['thumbnail' => 'https://books.google.com/x']]);
        $this->load([self::DUNE]);

        $found = $this->getJson('/books?search='.urlencode('Duna Frank Herbert'))->assertOk()->json('data.0');

        $this->assertSame([Book::sole()->id, 'Arrakis.', 'https://books.google.com/x'], [$found['id'], $found['description'], $found['thumbnail']]);
        $this->assertSame('Arrakis.', Book::sole()->description);
        Http::assertSentCount(count(Http::recorded(fn (Request $request) => str_contains($request->url(), 'googleapis'))));
    }
}
