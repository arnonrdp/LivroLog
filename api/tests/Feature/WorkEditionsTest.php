<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Review;
use App\Models\Tag;
use App\Models\User;
use App\Services\MultiSourceBookSearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WorkEditionsTest extends TestCase
{
    use RefreshDatabase;

    private Book $paper;

    private Book $hard;

    private Book $english;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->paper = $this->edition('A empregada', '9786555650181', ['language' => 'pt-BR', 'format' => 'paperback', 'published_date' => '2023-01-01', 'amazon_asin' => '6555650184']);
        $this->hard = $this->edition('A empregada', '9788580418897', ['language' => 'pt-BR', 'format' => 'hardcover', 'published_date' => '2020-01-01', 'amazon_asin' => '8580418895']);
        $this->english = $this->edition('The Housemaid', '9781538742570', ['language' => 'en', 'format' => 'paperback', 'published_date' => '2024-01-01', 'amazon_asin' => '1538742578']);
        Book::whereKey($this->english->id)->update(['work_id' => $this->paper->work_id]);

        Sanctum::actingAs($this->user = User::factory()->create());
    }

    private function edition(string $title, string $isbn, array $more = []): Book
    {
        return Book::factory()->create(['title' => $title, 'subtitle' => null, 'authors' => 'Freida McFadden', 'isbn' => $isbn, 'categories' => null,
            'thumbnail' => "https://covers.openlibrary.org/b/isbn/$isbn-L.jpg", ...$more]);
    }

    private function shelve(Book $book, ?User $user = null, array $pivot = []): void
    {
        DB::table('users_books')->insert(['user_id' => ($user ?? User::factory()->create())->id, 'book_id' => $book->id, 'added_at' => now(), 'is_private' => false, 'reading_status' => 'read', ...$pivot]);
    }

    private function outsideBooks(array $books = []): void
    {
        $this->mock(MultiSourceBookSearchService::class)->shouldReceive('search')->andReturn(['data' => $books]);
    }

    public function test_the_default_cover_is_the_printed_one_in_portuguese_with_most_readers(): void
    {
        $default = fn () => $this->getJson("/books/{$this->english->id}/editions")->assertOk()->json('default_book_id');

        // Nobody has it: the latest Brazilian one
        $this->assertSame($this->paper->id, $default());

        $this->shelve($this->hard);
        foreach (range(1, 3) as $_) {
            $this->shelve($this->english);
        }
        $this->assertSame($this->hard->id, $default());

        $this->hard->update(['format' => 'ebook']);
        $this->assertSame($this->paper->id, $default());
    }

    public function test_the_search_shows_each_work_once(): void
    {
        $google = ['google_id' => 'g1', 'title' => 'A Empregada', 'authors' => 'Freida McFadden', 'isbn' => '9786555651676', 'thumbnail' => 'https://example.com/c.jpg', 'language' => 'pt-BR'];
        $this->outsideBooks([$google, ['google_id' => 'g2', 'title' => 'A empregada: resumo', 'authors' => 'Outra Pessoa', 'isbn' => '9786500000016', 'thumbnail' => 'https://example.com/d.jpg']]);

        $rows = $this->getJson('/books?search=The Housemaid')->assertOk()->json('data');

        $this->assertCount(2, $rows);
        $this->assertSame($this->paper->id, $rows[0]['id']);
        $this->assertSame('The Housemaid', $rows[0]['found_title']);
        $this->assertSame(4, $rows[0]['editions_count']);
        $this->assertSame(['g1'], array_column($rows[0]['other_editions'], 'google_id'));
        $this->assertNull($rows[1]['work_id']);
        $this->assertSame(1, $rows[1]['editions_count']);
    }

    public function test_a_row_that_has_the_title_of_another_says_what_it_is(): void
    {
        $this->paper->update(['subtitle' => 'Bem-vinda à família']);
        $this->outsideBooks([
            ['google_id' => 'g1', 'title' => 'A empregada', 'authors' => 'Freida McFadden', 'isbn' => '9786555651676', 'language' => 'pt-BR', 'categories' => ['Fiction']],
            ['google_id' => 'g2', 'title' => 'A empregada', 'subtitle' => 'em quadrinhos', 'authors' => 'Freida McFadden', 'isbn' => '9786500000016', 'language' => 'pt-BR', 'categories' => ['Comics & Graphic Novels']],
        ]);

        $rows = $this->getJson('/books?search=a empregada')->assertOk()->json('data');

        $this->assertSame(['Bem-vinda à família', 'em quadrinhos'], array_column($rows, 'subtitle'));
        $this->assertArrayNotHasKey('publisher', $rows[0]);
    }

    public function test_an_isbn_finds_its_very_edition(): void
    {
        $this->outsideBooks();

        $this->assertSame($this->hard->id, $this->getJson('/books?search=9788580418897')->json('data.0.id'));
        $this->getJson('/books/isbn/85-8041-889-5')->assertOk()->assertJson(['id' => $this->hard->id, 'editions_count' => 3]);
        $this->getJson('/books/isbn/9788580418890')->assertStatus(422);
        $this->getJson('/books/isbn/9788532530783')->assertNotFound();
    }

    public function test_an_isbn_we_do_not_have_is_asked_outside(): void
    {
        $this->outsideBooks([['google_id' => 'g1', 'title' => 'Outro livro', 'authors' => 'Alguém', 'isbn' => '9788532530783']]);

        $this->getJson('/books/isbn/8532530788')->assertOk()->assertJson(['id' => null, 'title' => 'Outro livro']);
    }

    /**
     * "Harry Potter e a Pedra Filosofal" was added from Amazon by its ASIN, before we knew its ISBN
     */
    public function test_an_edition_without_an_isbn_is_found_by_the_asin_that_is_its_isbn(): void
    {
        $book = $this->edition('Harry Potter e a Pedra Filosofal', '9788532511010', ['authors' => 'J. K. Rowling', 'amazon_asin' => '8532511015', 'google_id' => null]);
        DB::table('books')->where('id', $book->id)->update(['isbn' => null]);
        // Its ASIN was looked up by title: it is of the edition by Companhia das Letras
        $google = $this->edition('A Revolução dos Bichos', '9788582851203', ['authors' => 'George Orwell', 'amazon_asin' => '8582851200', 'google_id' => '51yKEQAAQBAJ']);
        DB::table('books')->where('id', $google->id)->update(['isbn' => null]);
        $outside = ['id' => null, 'title' => 'Harry Potter e a Pedra Filosofal', 'authors' => 'J. K. Rowling', 'isbn' => '9788532511010', 'language' => 'pt-BR', 'thumbnail' => 'https://books.google.com/x.jpg'];
        $this->outsideBooks([$outside]);

        $this->getJson('/books/isbn/8532511015')->assertOk()->assertJson(['id' => $book->id]);
        $this->getJson('/books/isbn/978-85-325-1101-0')->assertOk()->assertJson(['id' => $book->id]);
        $this->getJson('/books/isbn/9788582851203')->assertNotFound();

        foreach (['9788532511010', 'Harry Potter e a Pedra Filosofal'] as $query) {
            $found = $this->getJson('/books?search='.urlencode($query))->assertOk()->json('data');
            $this->assertSame([$book->id], array_column($found, 'id'));
            $this->assertEmpty($found[0]['other_editions'] ?? []);
        }

        $count = Book::count();
        $this->postJson('/books', $outside)->assertOk()->assertJsonPath('book.id', $book->id);
        $this->postJson('/user/books', $outside)->assertJsonPath('book.id', $book->id);
        $this->assertSame($count, Book::count());
    }

    public function test_a_book_added_by_its_asin_gets_the_isbn_unless_it_is_taken(): void
    {
        $new = fn (array $data) => Book::create(['title' => 'Livro', 'authors' => 'Alguém', 'asin_status' => 'completed', ...$data])->isbn;

        $this->assertSame('9788532511010', $new(['amazon_asin' => '8532511015']));
        $this->assertNull($new(['amazon_asin' => '8532511015']));
        $this->assertNull($new(['amazon_asin' => 'B0C1234567']));
        $this->assertNull($new(['amazon_asin' => '8582851200', 'google_id' => '51yKEQAAQBAJ']));
    }

    public function test_the_editions_from_outside_tell_their_publisher_year_and_format(): void
    {
        Http::fake(['www.googleapis.com/*' => Http::response(['items' => [
            ['id' => 'g1', 'volumeInfo' => ['title' => 'A empregada (Capa Dura)', 'authors' => ['Freida McFadden'], 'language' => 'pt-BR', 'publisher' => 'Outra Editora', 'publishedDate' => '2022-05',
                'imageLinks' => ['thumbnail' => 'https://books.google.com/x.jpg'], 'industryIdentifiers' => [['type' => 'ISBN_13', 'identifier' => '9788532530783']]]],
        ]])]);

        $other = $this->getJson('/books?search='.urlencode('A empregada'))->assertOk()->json('data.0.other_editions.0');
        $this->assertSame(['Outra Editora', '2022-05', 'hardcover'], [$other['publisher'], $other['published_date'], $other['format']]);

        $id = $this->postJson('/user/books', ['google_id' => null, ...$other])->assertCreated()->json('book.id');
        $book = Book::find($id);
        $this->assertSame(['Outra Editora', '2022-05-01', 'hardcover'], [$book->publisher, $book->published_date->format('Y-m-d'), $book->format]);
    }

    public function test_a_brazilian_book_that_google_calls_english_is_kept_in_portuguese(): void
    {
        $synopsis = 'O piloto cai no deserto e encontra um menino que veio de um planeta muito pequeno, com uma rosa e três vulcões para cuidar.';
        $save = fn (array $data) => Book::create(['authors' => 'Alguém', 'language' => 'en', 'description' => $synopsis, ...$data])->refresh()->language;

        $this->assertSame('pt-BR', $save(['title' => 'O pequeno príncipe', 'isbn' => '9786550971205']));
        // In English, published in Brazil for who learns it
        $this->assertSame('en', $save(['title' => 'The Little Prince', 'isbn' => '9788532530783']));
        $this->assertSame('en', $save(['title' => 'O pequeno príncipe', 'isbn' => '9781649374080']));
    }

    public function test_ratings_reviews_and_readers_are_of_the_work_and_each_person_counts_once(): void
    {
        $twice = User::factory()->create();
        foreach ([[$this->paper, 1, '2026-01-01'], [$this->english, 5, '2026-06-01']] as [$book, $rating, $date]) {
            $this->shelve($book, $twice);
            Review::factory()->create(['user_id' => $twice->id, 'book_id' => $book->id, 'rating' => $rating, 'visibility_level' => 'public', 'created_at' => $date]);
        }
        $this->shelve($this->hard);
        $this->shelve($this->hard, null, ['is_private' => true]);
        Review::factory()->create(['book_id' => $this->hard->id, 'rating' => 3, 'visibility_level' => 'public', 'created_at' => '2026-03-01']);
        Review::factory()->create(['book_id' => $this->hard->id, 'rating' => 1, 'visibility_level' => 'private']);

        foreach ([$this->paper, $this->hard, $this->english] as $book) {
            $this->getJson("/books/{$book->id}/stats")->assertOk()->assertJson(['total_readers' => 2, 'review_count' => 2, 'average_rating' => 4]);
            $this->getJson("/books/{$book->id}/reviews")->assertOk()->assertJsonPath('meta.total', 2)
                ->assertJsonPath('data.0.edition.id', $this->english->id)->assertJsonPath('data.0.edition.year', '2024')
                ->assertJsonPath('data.1.edition.format', 'hardcover');
            $this->assertSame([4, 2], [(int) $book->fresh()->average_rating, $book->fresh()->reviews_count]);
        }
    }

    public function test_the_readers_own_review_comes_first_and_says_which_book_it_is_of(): void
    {
        $mine = fn (string $date, $book) => Review::factory()->create(['user_id' => $this->user->id, 'book_id' => $book->id, 'visibility_level' => 'public', 'created_at' => $date]);
        $mine('2026-01-01', $this->paper);
        $mine('2026-02-01', $this->hard);
        Review::factory()->create(['book_id' => $this->hard->id, 'visibility_level' => 'public', 'created_at' => '2026-03-01']);

        $reviews = $this->getJson("/books/{$this->paper->id}?with[]=reviews")->assertOk()->json('reviews');
        $this->assertSame([[$this->user->id, $this->paper->id], $this->hard->id], [[$reviews[0]['user_id'], $reviews[0]['book_id']], $reviews[1]['book_id']]);
        $this->assertCount(2, $reviews);
    }

    public function test_who_reviewed_an_edition_does_not_review_another(): void
    {
        $review = Review::factory()->create(['user_id' => $this->user->id, 'book_id' => $this->paper->id]);

        $this->postJson('/reviews', ['book_id' => $this->english->id, 'content' => 'De novo', 'rating' => 5, 'visibility_level' => 'public'])
            ->assertStatus(409)->assertJson(['existing_review_id' => $review->id]);
    }

    public function test_changing_the_cover_takes_everything_along_and_can_be_undone(): void
    {
        $this->shelve($this->paper, $this->user, ['added_at' => '2025-02-03 10:00:00', 'read_at' => '2025-03-04', 'is_private' => true, 'reading_status' => 're_reading', 'position' => 7, 'own_format' => 'pocket']);
        $tag = Tag::factory()->create(['user_id' => $this->user->id]);
        DB::table('user_book_tags')->insert(['user_id' => $this->user->id, 'book_id' => $this->paper->id, 'tag_id' => $tag->id]);
        $review = Review::factory()->create(['user_id' => $this->user->id, 'book_id' => $this->paper->id, 'rating' => 4]);
        $state = fn () => [
            collect(DB::table('users_books')->get())->map(fn ($row) => collect($row)->except('updated_at')->all())->all(),
            DB::table('user_book_tags')->get(['book_id', 'tag_id'])->map(fn ($row) => (array) $row)->all(),
            $review->fresh()->only(['book_id', 'rating', 'content']),
        ];
        $before = $state();

        $this->putJson("/user/books/{$this->paper->id}/replace", ['new_book_id' => $this->hard->id])->assertOk()
            ->assertJsonPath('book.id', $this->hard->id)->assertJsonPath('book.pivot.own_format', null)->assertJsonPath('book.reviews.0.id', $review->id);

        [$shelf, $tags, $after] = $state();
        $this->assertSame([...$before[0][0], 'book_id' => $this->hard->id, 'own_format' => null], $shelf[0]);
        $this->assertSame([['book_id' => $this->hard->id, 'tag_id' => $tag->id]], $tags);
        $this->assertSame([$this->hard->id, 4], [$after['book_id'], $after['rating']]);

        $this->putJson("/user/books/{$this->hard->id}/replace", ['new_book_id' => $this->paper->id, 'own_format' => 'pocket'])->assertOk();
        $this->assertSame($before, $state());
    }

    public function test_changing_the_cover_never_deletes_a_review(): void
    {
        $this->shelve($this->paper, $this->user);
        Review::factory()->create(['user_id' => $this->user->id, 'book_id' => $this->paper->id]);
        Review::factory()->create(['user_id' => $this->user->id, 'book_id' => $this->hard->id]);

        $this->putJson("/user/books/{$this->paper->id}/replace", ['new_book_id' => $this->hard->id])->assertOk();

        $this->assertSame(2, Review::count());
    }

    public function test_the_reader_corrects_the_format_only_of_their_copy(): void
    {
        $this->shelve($this->paper, $this->user);

        $this->patchJson("/user/books/{$this->paper->id}", ['own_format' => 'pocket'])->assertOk()->assertJson(['own_format' => 'pocket']);
        $this->patchJson("/user/books/{$this->paper->id}", ['own_format' => 'papyrus'])->assertStatus(422);

        $this->getJson("/books/{$this->paper->id}?with=pivot")->assertJson(['format' => 'paperback', 'pivot' => ['own_format' => 'pocket']]);
        $this->assertSame('paperback', $this->paper->fresh()->format);
    }

    public function test_amazon_sells_another_edition_when_this_one_has_no_asin(): void
    {
        Book::whereKey($this->english->id)->update(['amazon_asin' => null]);

        $book = $this->getJson("/books/{$this->english->id}")->assertOk()->assertJson(['amazon_other_edition' => true])->json();
        $this->assertStringContainsString('/dp/6555650184', json_encode($book['amazon_links'], JSON_UNESCAPED_SLASHES));

        $own = $this->getJson("/books/{$this->hard->id}")->assertJson(['amazon_other_edition' => false])->json();
        $this->assertStringContainsString('/dp/8580418895', json_encode($own['amazon_links'], JSON_UNESCAPED_SLASHES));
    }
}
