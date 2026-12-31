<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GoodReadsImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ['Title', 'Author', 'ISBN', 'ISBN13', 'My Rating', 'Date Read', 'Exclusive Shelf', 'My Review', 'Spoiler'];

    private User $user;

    private Book $book;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->book = Book::factory()->create(['title' => 'Dom Casmurro', 'authors' => 'Machado de Assis', 'isbn' => '9788535910667']);

        Sanctum::actingAs($this->user);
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
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, self::HEADERS, escape: '');
        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn (string $header) => $row[$header] ?? '', self::HEADERS), escape: '');
        }
        rewind($handle);

        return $this->post('/user/goodreads-imports', [
            'file' => UploadedFile::fake()->createWithContent('goodreads_library_export.csv', stream_get_contents($handle)),
        ], ['Accept' => 'application/json'])->assertSuccessful();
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

    public function test_rating_and_review_are_imported_as_a_private_review(): void
    {
        $this->import($this->row(['My Rating' => '4', 'My Review' => 'Capitu &amp; Bentinho<br/>"Olhos de ressaca"', 'Spoiler' => 'true']));

        $review = Review::sole();
        $this->assertSame($this->user->id, $review->user_id);
        $this->assertSame($this->book->id, $review->book_id);
        $this->assertSame(4, $review->rating);
        $this->assertSame("Capitu & Bentinho\n\"Olhos de ressaca\"", $review->content);
        $this->assertSame('private', $review->visibility_level);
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
        $this->import($this->row(['My Rating' => '1', 'My Review' => 'Segredo']));

        $this->getJson("/user/books/{$this->book->id}")->assertOk()->assertJsonCount(1, 'reviews');

        $stranger = User::factory()->create();
        $stranger->books()->attach($this->book->id, ['added_at' => now()]);
        Sanctum::actingAs($stranger);

        $this->getJson("/user/books/{$this->book->id}")->assertOk()->assertJsonCount(0, 'reviews');
        $this->getJson("/users/{$this->user->id}/books/{$this->book->id}")->assertOk()->assertJsonCount(0, 'reviews');
        $this->getJson("/books/{$this->book->id}?with=reviews")->assertOk()->assertJsonCount(0, 'reviews');
    }
}
