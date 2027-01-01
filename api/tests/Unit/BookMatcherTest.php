<?php

namespace Tests\Unit;

use App\Services\BookMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BookMatcherTest extends TestCase
{
    #[DataProvider('titles')]
    public function test_same_title(bool $same, string $wanted, string $title): void
    {
        $this->assertSame($same, BookMatcher::sameTitle($wanted, $title));
    }

    public static function titles(): array
    {
        return [
            [true, 'Capitães da Areia', 'CAPITAES DA AREIA'],
            [true, 'Duna (Crônicas de Duna, #1)', 'Duna'],
            [true, 'The Hobbit', 'Hobbit'],
            [true, 'Sapiens: Uma breve história', 'Sapiens - Uma breve história'],
            [true, '1984', '1984'],
            [false, 'Duna', 'Messias de Duna'],
            [false, 'Duna', 'Duna (graphic novel)'],
            [false, 'Tudo é rio', 'Tudo o que posso te contar'],
            [false, 'Diário de um Banana (Vol. 1)', 'Diário de um Banana (Vol. 2)'],
            [false, '', ''],
        ];
    }

    #[DataProvider('authors')]
    public function test_same_author(bool $same, string $wanted, ?string $authors): void
    {
        $this->assertSame($same, BookMatcher::sameAuthor($wanted, $authors));
    }

    public static function authors(): array
    {
        return [
            [true, 'Machado de Assis', 'Assis, Machado de'],
            [true, 'Machado de Assis', 'Joaquim Maria Machado de Assis'],
            [true, 'J.K. Rowling', 'Rowling, J.K., Wyler, Lia'],
            [true, 'Fiódor Dostoiévski', 'Fyodor Dostoyevsky'],
            [true, 'Liev Tolstói', 'Leo Tolstoy'],
            [false, 'Frank Herbert', 'Brian Herbert'],
            [false, 'Graciliano Ramos', 'Tomás Rodrigues'],
            [false, 'Graciliano Ramos', null],
        ];
    }

    public function test_isbn_is_validated_and_an_asin_is_not_one(): void
    {
        $this->assertSame('9788535910667', BookMatcher::isbn13('="9788535910667"'));
        $this->assertSame('9788535910667', BookMatcher::isbn13('85-359-1066-2'));
        $this->assertSame(['9781944526177', '194452617X'], BookMatcher::isbnForms('194452617X'));

        foreach (['B00FFIVIPS', '0', '', null, '1234567890', '9788535910668', 'UOM:39015019070021', '9.78854E+12'] as $invalid) {
            $this->assertNull(BookMatcher::isbn13($invalid));
        }
    }

    public function test_format_in_the_title(): void
    {
        foreach ([
            'O Pequeno Príncipe (Capa Dura): Capa Dura' => 'hardcover',
            'Memórias Póstumas de Brás Cubas - Coleção de Bolso' => 'pocket',
            'O conde de Monte Cristo: edição bolso de luxo' => 'pocket',
            'Quem pensa enriquece - LIVRO DE BOLSO' => 'pocket',
            'Dom Casmurro (Pocket)' => 'pocket',
            'A Arte da Prudência: Oráculo de Bolso' => null,
            'A Pocket Full of Rye' => null,
            'O pequeno príncipe' => null,
        ] as $title => $format) {
            $this->assertSame($format, BookMatcher::formatInTitle($title), $title);
        }

        $this->assertSame(['paperback', 'hardcover', 'pocket', null], array_map(BookMatcher::formatOfBinding(...), ['Capa comum', 'Hardcover', 'Mass Market Paperback', null]));
    }

    public function test_language_of_a_brazilian_book(): void
    {
        $synopsis = 'O piloto cai no deserto e encontra um menino que veio de um planeta muito pequeno, com uma rosa e três vulcões para cuidar.';
        $language = fn (string $title, string $label, string $isbn = '9786550971205') => BookMatcher::languageOf(['title' => $title, 'language' => $label, 'isbn' => $isbn, 'description' => $synopsis]);

        foreach (['A Odisseia', 'O pequeno príncipe', 'A maldição do verdadeiro amor (Sucesso no TikTok)', 'A preguiça veloz'] as $title) {
            $this->assertSame('pt-BR', $language($title, 'en'), $title);
        }
        $this->assertSame('en', $language('The Little Prince', 'English'));
        $this->assertSame('es', $language('La casa de los espíritus', 'es'));
        $this->assertSame('en', $language('Verity', 'en'));
        $this->assertSame('en', $language('O pequeno príncipe', 'en', '9781649374080'));
    }

    public function test_best_match(): void
    {
        // How Google has the second volume
        $second = ['title' => 'Persépolis', 'subtitle' => '2', 'authors' => 'Marjane Satrapi', 'language' => 'pt-BR'];
        $this->assertNull(BookMatcher::best([$second], 'Persépolis', 'Marjane Satrapi'));
        $this->assertSame($second, BookMatcher::best([$second], 'Persépolis 2', 'Marjane Satrapi'));

        $book = fn (string $title, string $authors, string $language = 'pt-BR', ?string $isbn = null) => compact('title', 'authors', 'language', 'isbn');

        // Portuguese wins, whatever the order
        $pt = $book('Verity', 'Colleen Hoover', 'Português');
        $this->assertSame($pt, BookMatcher::best([$book('Verity', 'Colleen Hoover', 'es'), $book('Verity - Edição especial', 'Colleen Hoover'), $pt], 'Verity', 'Colleen Hoover'));

        // The same ISBN wins over the language
        $en = $book('Verity', 'Colleen Hoover', 'en', '9780451524935');
        $this->assertSame($en, BookMatcher::best([$pt, $en], 'Verity', 'Colleen Hoover', '0451524934'));

        // A subtitle on one side only is fine, unless there are several to choose from
        $sapiens = $book('Sapiens (Nova edição): Uma breve história da humanidade', 'Harari, Yuval Noah');
        $this->assertSame($sapiens, BookMatcher::best([$sapiens], 'Sapiens', 'Yuval Noah Harari'));
        $this->assertNull(BookMatcher::best([
            $book('O Senhor dos Anéis: A Sociedade do Anel', 'J.R.R. Tolkien'),
            $book('O Senhor dos Anéis: As duas torres', 'J.R.R. Tolkien'),
        ], 'O Senhor dos Anéis', 'J.R.R. Tolkien'));

        // Skoob files may have no author: fine when only one person wrote a book with that title
        $this->assertNotNull(BookMatcher::best([$book('Persépolis', 'Marjane Satrapi')], 'Persépolis', ''));
        $this->assertNull(BookMatcher::best([$book('Refúgio', 'Ana Souza'), $book('Refúgio', 'Pedro Lima')], 'Refúgio', ''));
    }
}
