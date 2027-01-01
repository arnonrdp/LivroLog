<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Work;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WorkTest extends TestCase
{
    use RefreshDatabase;

    private function book(string $title, string $authors, array $more = []): Book
    {
        return Book::factory()->create(['subtitle' => null, 'categories' => null, ...$more, 'title' => $title, 'authors' => $authors]);
    }

    public static function editions(): array
    {
        $rowling = 'J.K. Rowling';
        $exupery = 'Antoine de Saint-Exupéry';

        return [
            'name written backwards' => [['O Hobbit', 'J.R.R. Tolkien'], ['O Hobbit', 'Tolkien, J.R.R.'], true],
            'note of edition' => [['Vidas secas', 'Graciliano Ramos'], ['Vidas secas: edição de luxo', 'Graciliano Ramos'], true],
            'name of the series' => [['Hush, Hush', 'Becca Fitzpatrick'], ['Hush, Hush (Saga Hush, Hush 1)', 'Becca Fitzpatrick'], true],
            'another author' => [['Fury', 'Salman Rushdie'], ['The Fury', 'Alex Michaelides'], false],
            'another volume' => [['Harry Potter e a Câmara Secreta', $rowling], ['Harry Potter e a Câmara Secreta: 2', $rowling], false],
            'parts of a book' => [['Hush, Hush', 'Becca Fitzpatrick'], ['Hush, Hush: Parts I & II', 'Becca Fitzpatrick'], false],
            'graphic novel' => [['Animal Farm', 'George Orwell'], ['Animal Farm: The Graphic Novel', 'George Orwell'], false],
            'signed first by who adapted it' => [['O Pequeno Príncipe', $exupery], ['O Pequeno Príncipe', "Louise Greig, $exupery"], false],
            'without author' => [['O Hobbit', 'J.R.R. Tolkien'], ['O Hobbit', ''], false],
        ];
    }

    #[DataProvider('editions')]
    public function test_a_new_book_joins_its_work_only_when_there_is_no_doubt(array $one, array $other, bool $same): void
    {
        $this->assertSame($same, $this->book(...$one)->work_id === $this->book(...$other)->work_id);
        $this->assertSame($same ? 1 : 2, Work::count());
    }

    public function test_a_title_that_could_be_of_two_works_gets_its_own(): void
    {
        $first = $this->book('Duna: Messias', 'Frank Herbert');
        $second = $this->book('Duna: Herdeiras', 'Frank Herbert');

        $this->assertCount(3, array_unique([$first->work_id, $second->work_id, $this->book('Duna', 'Frank Herbert')->work_id]));
    }

    public function test_a_book_looks_for_its_work_again_when_its_title_is_known(): void
    {
        $hobbit = $this->book('O Hobbit', 'J.R.R. Tolkien');
        $unknown = $this->book('Book - 9788595084742', 'J.R.R. Tolkien');
        $this->assertNotSame($hobbit->work_id, $unknown->work_id);

        $unknown->update(['title' => 'O Hobbit']);

        $this->assertSame($hobbit->work_id, $unknown->fresh()->work_id);
        $this->assertSame(1, Work::count());
    }

    public function test_deleting_the_last_edition_deletes_the_work_only(): void
    {
        $one = $this->book('O Hobbit', 'J.R.R. Tolkien');
        $other = $this->book('O Hobbit', 'J.R.R. Tolkien');

        $one->delete();
        $this->assertSame(1, Work::count());

        $other->delete();
        $this->assertSame(0, Work::count());
    }

    public function test_join_puts_checked_editions_together_and_changes_nothing_else(): void
    {
        $pt = $this->book('A Revolução dos Bichos', 'George Orwell');
        $en = $this->book('Animal Farm', 'George Orwell');
        $alone = $this->book('1984', 'George Orwell');
        $before = Book::orderBy('id')->get()->makeHidden('work_id')->toArray();

        $file = tempnam(sys_get_temp_dir(), 'works');
        file_put_contents($file, json_encode([$pt->id, $en->id])."\n");

        $this->artisan('works:join', ['file' => $file])->expectsOutputToContain('1 would be joined')->assertSuccessful();
        $this->assertSame(3, Work::count());

        $this->artisan('works:join', ['file' => $file, '--write' => true])->expectsOutputToContain('1 joined, 2 works for 3 books')->assertSuccessful();
        $this->assertSame($pt->fresh()->work_id, $en->fresh()->work_id);
        $this->assertNotSame($pt->fresh()->work_id, $alone->fresh()->work_id);
        $this->assertSame($before, Book::orderBy('id')->get()->makeHidden('work_id')->toArray());

        // Again: there is nothing left to join
        $this->artisan('works:join', ['file' => $file, '--write' => true])->expectsOutputToContain('0 joined')->assertSuccessful();

        file_put_contents($file, json_encode([$pt->id, 'B-NONE-NONE'])."\n");
        $this->artisan('works:join', ['file' => $file, '--write' => true])->expectsOutputToContain('B-NONE-NONE')->assertFailed();
        unlink($file);
    }
}
