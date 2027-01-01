<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\User;
use App\Services\AmazonEnrichmentService;
use App\Services\BookMatcher;
use App\Services\GoodReadsImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A book takes a cover and a synopsis only from a record with its own ISBN, in its own language
 */
class BookCompletionTest extends TestCase
{
    use RefreshDatabase;

    private const ISBN = '9786550975142';

    // An illustrated adaptation: same title and author, also in Portuguese and from Brazil
    private const OTHER_ISBN = '9786555306408';

    private const COVER = 'https://books.google.com/books/content?id=vol&img=1';

    private const SYNOPSIS = 'Raskólnikov é um jovem estudante que não sabe como acabou pobre. Ele faz uma coisa horrível e a culpa vai consumi-lo.';

    private const ENGLISH = 'Newlyweds Tricia and Ethan are searching for the house of their dreams. But when they visit the remote manor, a storm traps them at the estate.';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.amazon.creators_api.enabled' => false, 'services.amazon.pa_api_key' => null, 'services.amazon.sitestripe_enabled' => false]);
    }

    private function book(array $data = []): Book
    {
        // With its ASIN, so that saving it asks nobody for the cover
        return Book::factory()->create(['title' => 'Crime e castigo', 'authors' => 'Fiódor Dostoiévski', 'isbn' => self::ISBN, 'amazon_asin' => '655097514X', 'google_id' => null, 'language' => 'pt-BR', 'thumbnail' => null, 'description' => null, 'enriched_at' => null, 'info_quality' => 'enhanced', ...$data]);
    }

    private function google(string $isbn, string $synopsis = self::SYNOPSIS, string $language = 'pt-BR'): void
    {
        $volume = ['id' => 'bPXUEAAAQBAJ', 'volumeInfo' => [
            'title' => 'Crime e Castigo', 'authors' => ['Fiódor Dostoiévski'], 'language' => $language, 'description' => $synopsis,
            'imageLinks' => ['thumbnail' => self::COVER], 'industryIdentifiers' => [['type' => 'ISBN_13', 'identifier' => $isbn]],
        ]];

        Http::fake([
            'www.googleapis.com/books/v1/volumes/*' => Http::response($volume),
            'www.googleapis.com/*' => Http::response(['items' => [$volume]]),
            '*' => Http::response('', 404),
        ]);
    }

    private function search(): void
    {
        $this->getJson('/books?search='.urlencode('Crime e castigo'))->assertOk();
    }

    private function import(): void
    {
        app(GoodReadsImportService::class)->importRow(User::factory()->create(), ['Title' => 'Crime e castigo', 'Author' => 'Fiódor Dostoiévski', 'ISBN13' => self::ISBN]);
    }

    private function shelve(array $with = []): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/user/books', ['isbn' => self::ISBN, ...$with])->assertCreated();
    }

    public static function paths(): array
    {
        return [
            'search' => [fn (self $test) => $test->search()],
            'import' => [fn (self $test) => $test->import()],
            'shelf' => [fn (self $test) => $test->shelve()],
            'shelf, by the volume of Google' => [fn (self $test) => $test->shelve(['google_id' => 'bPXUEAAAQBAJ']), ['info_quality' => 'basic', 'enriched_at' => '2026-01-01']],
        ];
    }

    #[DataProvider('paths')]
    public function test_takes_them_from_the_same_isbn(\Closure $path, array $data = []): void
    {
        $this->google(self::ISBN);
        $this->book($data);

        $path($this);

        $this->assertSame([self::COVER, self::SYNOPSIS], [Book::sole()->thumbnail, Book::sole()->description]);
    }

    #[DataProvider('paths')]
    public function test_leaves_them_empty_when_the_isbn_is_another(\Closure $path, array $data = []): void
    {
        $this->google(self::OTHER_ISBN);
        $this->book($data);

        $path($this);

        $book = Book::firstWhere('isbn', self::ISBN);
        $this->assertSame([null, null], [$book->thumbnail, $book->description]);
    }

    #[DataProvider('paths')]
    public function test_leaves_out_a_synopsis_in_another_language_whatever_google_calls_it(\Closure $path, array $data = []): void
    {
        $this->google(self::ISBN, self::ENGLISH);
        $this->book($data);

        $path($this);

        $this->assertSame([self::COVER, null], [Book::sole()->thumbnail, Book::sole()->description]);
    }

    public function test_a_new_book_does_not_take_them_from_another_edition(): void
    {
        $this->google(self::OTHER_ISBN);

        $this->import();

        $this->assertSame([self::ISBN, null, null], [Book::sole()->isbn, Book::sole()->thumbnail, Book::sole()->description]);
    }

    public function test_a_book_created_by_its_isbn_does_not_take_them_from_another_edition(): void
    {
        $this->google(self::OTHER_ISBN);

        $this->shelve();

        $this->assertSame([self::ISBN, null, null], [Book::sole()->isbn, Book::sole()->thumbnail, Book::sole()->description]);
    }

    public function test_a_book_created_from_google_does_not_take_a_synopsis_in_another_language(): void
    {
        $this->google(self::ISBN, self::ENGLISH);

        $this->shelve(['google_id' => 'bPXUEAAAQBAJ']);

        $this->assertSame([self::COVER, null], [Book::sole()->thumbnail, Book::sole()->description]);
    }

    public function test_a_new_book_in_english_keeps_its_synopsis_even_if_google_calls_it_portuguese(): void
    {
        $this->google('9780804139298', self::ENGLISH);

        $this->shelve(['isbn' => '9780804139298', 'google_id' => 'bPXUEAAAQBAJ']);

        $this->assertSame(self::ENGLISH, Book::sole()->description);
    }

    public function test_amazon_data_follows_the_same_rule(): void
    {
        Http::fake(['*' => Http::response('', 404)]);
        $update = new \ReflectionMethod(AmazonEnrichmentService::class, 'updateBookWithAmazonData');
        $data = ['thumbnail' => 'https://m.media-amazon.com/images/I/a.jpg', 'description' => self::SYNOPSIS, 'title' => 'Crime e castigo', 'authors' => 'Fiódor Dostoiévski'];

        foreach (['6555306408' => [null, null], '655097514X' => [$data['thumbnail'], self::SYNOPSIS]] as $asin => $expected) {
            $book = $this->book(['amazon_asin' => null]);
            $update->invoke(app(AmazonEnrichmentService::class), $book, [...$data, 'amazon_asin' => (string) $asin]);

            $this->assertSame($expected, [$book->fresh()->thumbnail, $book->fresh()->description]);
            $book->delete();
        }
    }

    public function test_tells_the_language_of_a_synopsis_by_its_text(): void
    {
        $this->assertTrue(BookMatcher::isInLanguage(self::SYNOPSIS, 'pt-BR', 'en'));
        $this->assertFalse(BookMatcher::isInLanguage('<p>'.self::ENGLISH.'</p>', 'pt-BR', 'pt-BR'));
        $this->assertTrue(BookMatcher::isInLanguage(self::ENGLISH, 'en'));
        $this->assertFalse(BookMatcher::isInLanguage('Un planeta desierto en el que los hombres luchan por la especia, y un joven con una misión que no conoce.', 'pt-BR'));
        $this->assertTrue(BookMatcher::isInLanguage('Arrakis.', 'pt-BR')); // Too short to tell
        $this->assertFalse(BookMatcher::isInLanguage('Arrakis.', 'pt-BR', 'es'));
        $this->assertTrue(BookMatcher::isInLanguage(self::ENGLISH, null));
        $this->assertTrue(BookMatcher::isInLanguage(null, 'pt-BR'));
    }
}
