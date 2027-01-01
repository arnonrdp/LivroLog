<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Review;
use App\Models\Tag;
use App\Models\User;
use App\Services\MultiSourceBookSearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
