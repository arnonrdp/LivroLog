<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserBookTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test user can get their library.
     */
    public function test_user_can_get_library(): void
    {
        $user = User::factory()->create();
        $book = Book::factory()->create();

        // Add book to user's library
        $user->books()->attach($book->id, [
            'added_at' => now(),
            'reading_status' => 'want_to_read',
        ]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/user/books');

        $response->assertStatus(200);

        // Response should contain at least one book
        $this->assertNotEmpty($response->json());
    }

    /**
     * Test user can add book to library.
     */
    public function test_user_can_add_book_to_library(): void
    {
        $user = User::factory()->create();
        $book = Book::factory()->create();

        Sanctum::actingAs($user);

        $response = $this->postJson('/user/books', [
            'book_id' => $book->id,
            'reading_status' => 'want_to_read',
        ]);

        $response->assertStatus(201);

        $this->assertDatabaseHas('users_books', [
            'user_id' => $user->id,
            'book_id' => $book->id,
            'reading_status' => 'want_to_read',
        ]);
    }

    /**
     * Test adding duplicate book returns already_in_library message.
     */
    public function test_adding_duplicate_book_returns_already_in_library(): void
    {
        $user = User::factory()->create();
        $book = Book::factory()->create();

        // Add book to library first
        $user->books()->attach($book->id, [
            'added_at' => now(),
            'reading_status' => 'want_to_read',
        ]);

        Sanctum::actingAs($user);

        $response = $this->postJson('/user/books', [
            'book_id' => $book->id,
            'reading_status' => 'reading',
        ]);

        // Implementation returns 200 with already_in_library flag
        $response->assertStatus(200)
            ->assertJson([
                'already_in_library' => true,
            ]);
    }

    /**
     * Test user can remove book from library.
     */
    public function test_user_can_remove_book_from_library(): void
    {
        $user = User::factory()->create();
        $book = Book::factory()->create();

        // Add book to library
        $user->books()->attach($book->id, [
            'added_at' => now(),
            'reading_status' => 'read',
        ]);

        Sanctum::actingAs($user);

        $response = $this->deleteJson("/user/books/{$book->id}");

        $response->assertStatus(200);

        $this->assertDatabaseMissing('users_books', [
            'user_id' => $user->id,
            'book_id' => $book->id,
        ]);
    }

    /**
     * Test removing non-existent book returns error.
     */
    public function test_removing_nonexistent_book_returns_error(): void
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user);

        $response = $this->deleteJson('/user/books/B-FAKE-BOOK');

        $response->assertStatus(404);
    }

    /**
     * Test user can get specific book from library.
     */
    public function test_user_can_get_specific_book_from_library(): void
    {
        $user = User::factory()->create();
        $book = Book::factory()->create();

        $user->books()->attach($book->id, [
            'added_at' => now(),
            'reading_status' => 'reading',
        ]);

        Sanctum::actingAs($user);

        $response = $this->getJson("/user/books/{$book->id}");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'id',
                'title',
            ]);
    }

    /**
     * Test unauthenticated user cannot access library.
     */
    public function test_unauthenticated_user_cannot_access_library(): void
    {
        $response = $this->getJson('/user/books');

        $response->assertStatus(401);
    }

    /**
     * Test user library is empty by default.
     */
    public function test_user_library_is_empty_by_default(): void
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user);

        $response = $this->getJson('/user/books');

        $response->assertStatus(200);

        // Empty library should return empty array
        $this->assertEmpty($response->json('data') ?? $response->json());
    }

    /**
     * Test user can add book with reading status.
     */
    public function test_user_can_add_book_with_reading_status(): void
    {
        $user = User::factory()->create();
        $book = Book::factory()->create();

        Sanctum::actingAs($user);

        $response = $this->postJson('/user/books', [
            'book_id' => $book->id,
            'reading_status' => 'reading',
        ]);

        $response->assertStatus(201);

        $this->assertDatabaseHas('users_books', [
            'user_id' => $user->id,
            'book_id' => $book->id,
            'reading_status' => 'reading',
        ]);
    }

    /**
     * Test user can add private book.
     */
    public function test_user_can_add_private_book(): void
    {
        $user = User::factory()->create();
        $book = Book::factory()->create();

        Sanctum::actingAs($user);

        $response = $this->postJson('/user/books', [
            'book_id' => $book->id,
            'reading_status' => 'read',
            'is_private' => true,
        ]);

        $response->assertStatus(201);

        $this->assertDatabaseHas('users_books', [
            'user_id' => $user->id,
            'book_id' => $book->id,
            'is_private' => true,
        ]);
    }

    public function test_the_review_leaves_the_shelf_with_the_book_and_nobody_elses_does(): void
    {
        [$user, $other] = User::factory()->count(2)->create();
        [$book, $kept] = Book::factory()->count(2)->create();

        foreach ([[$user, $book], [$user, $kept], [$other, $book]] as [$reader, $read]) {
            $reader->books()->attach($read->id, ['added_at' => now(), 'reading_status' => 'read']);
            $reader->reviews()->create(['book_id' => $read->id, 'rating' => 4, 'content' => '', 'visibility_level' => 'public']);
        }

        Sanctum::actingAs($user);
        $this->deleteJson("/user/books/{$book->id}")->assertOk();

        $this->assertSame([$kept->id], $user->reviews()->pluck('book_id')->all());
        $this->assertSame([$book->id], $other->reviews()->pluck('book_id')->all());
        $this->assertSame([1, 1], [$user->books()->count(), $other->books()->count()]);
    }

    public function test_a_book_with_zero_pages_is_one_whose_pages_nobody_knows(): void
    {
        Http::fake(['*' => Http::response(['totalItems' => 0])]);
        Sanctum::actingAs(User::factory()->create());

        $data = ['title' => 'Dom Casmurro', 'authors' => 'Machado de Assis', 'isbn' => '9788594318602', 'page_count' => 0];

        $this->assertNull($this->postJson('/books', $data)->assertCreated()->json('book.page_count'));
        $this->postJson('/user/books', $data)->assertCreated();
        $this->assertNull(Book::where('isbn', '9788594318602')->sole()->page_count);
    }

    public function test_errors_come_in_the_language_of_the_reader(): void
    {
        $send = fn (array $data, string $language) => $this->postJson('/books', $data, ['Accept-Language' => $language]);

        $this->getJson('/auth/me', ['Accept-Language' => 'pt-BR,pt;q=0.9'])->assertUnauthorized()->assertJson(['message' => 'Entre na sua conta para continuar.']);

        Sanctum::actingAs($user = User::factory()->create(['locale' => null]));
        $send(['page_count' => 'x'], 'pt-BR')->assertUnprocessable()
            ->assertJson(['message' => 'Preencha o campo título. (e mais 1 erro)', 'errors' => ['page_count' => ['O campo número de páginas precisa ser um número inteiro.']]]);

        app()->setLocale('en');
        $send([], 'en-US')->assertJson(['message' => 'The title field is required.']);

        // What the reader chose on the site wins over the browser
        $user->update(['locale' => 'pt']);
        $send([], 'en-US')->assertJson(['message' => 'Preencha o campo título.']);
    }
}
