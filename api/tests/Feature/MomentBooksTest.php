<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\User;
use App\Services\BookMatcher;
use App\Services\MomentBooks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MomentBooksTest extends TestCase
{
    use RefreshDatabase;

    private function item(string $isbn, string $section = 'nas-telas', string $from = '2027-01-05', string $to = '2027-03-14'): array
    {
        return ['secao' => $section, 'isbn' => $isbn, 'motivo' => "Motivo de {$isbn}", 'de' => $from, 'ate' => $to];
    }

    private function book(string $isbn, string $title, array $with = []): Book
    {
        return Book::factory()->create(['isbn' => $isbn, 'title' => $title, 'amazon_asin' => BookMatcher::isbnForms($isbn)[1], 'thumbnail' => 'https://covers.example/'.$isbn, 'batch' => 'lote', ...$with]);
    }

    public function test_the_list_in_the_repository_is_valid(): void
    {
        $list = json_decode(file_get_contents(resource_path('livros-do-momento.json')), true, flags: JSON_THROW_ON_ERROR);
        $isbns = array_column($list, 'isbn');

        $this->assertSame(array_unique($isbns), $isbns, 'the same book twice');
        foreach ($list as $item) {
            $this->assertSame(['secao', 'isbn', 'motivo', 'de', 'ate'], array_keys($item));
            $this->assertArrayHasKey($item['secao'], MomentBooks::SECTIONS, $item['isbn']);
            $this->assertMatchesRegularExpression('/^978\d{10}$/', $item['isbn']);
            $this->assertSame($item['isbn'], BookMatcher::isbn13($item['isbn']), 'wrong check digit');
            $this->assertNotSame('', trim($item['motivo']), $item['isbn']);
            foreach (['de', 'ate'] as $date) {
                $this->assertSame($item[$date], date('Y-m-d', strtotime($item[$date])), $item['isbn']);
            }
            $this->assertLessThanOrEqual($item['ate'], $item['de'], $item['isbn']);
        }
    }

    public function test_only_what_is_on_time_and_complete_shows_and_the_rest_is_reported(): void
    {
        $this->app->instance(MomentBooks::class, new MomentBooks([
            $this->item('9788556510204'),
            $this->item('9788535947908', from: '2027-02-01'),
            $this->item('9788576573005', to: '2027-01-04'),
            $this->item('9788584395712'),
            $this->item('9788535923698'),
            $this->item('9786555320350'),
            $this->item('9786555111101', 'mais-vendidos'),
            $this->item('9788551009833', 'mais-vendidos'),
        ]));
        $this->book('9788556510204', 'O problema dos três corpos');
        $this->book('9788535947908', 'Ainda não');
        $this->book('9788576573005', 'Já passou');
        $this->book('9788535923698', 'Sem capa', ['thumbnail' => null]);
        $this->book('9786555320350', 'Sem ASIN', ['amazon_asin' => null]);
        $this->book('9786555111101', 'Coisa de rico');
        $this->book('9788551009833', 'A última da lista');
        $left = ['9788584395712' => 'não está no catálogo', '9788535923698' => 'sem capa', '9786555320350' => 'sem ASIN'];

        // 23h of the day before in Brasília
        $this->travelTo('2027-01-05 02:00:00');
        $this->getJson('/books/moment')->assertOk()->assertExactJson(['data' => []]);

        $this->travelTo('2027-01-05 03:00:00');
        $sections = $this->getJson('/books/moment')->assertOk()->json('data');
        $this->assertSame(['Nas telas', 'Mais vendidos'], array_column($sections, 'title'));
        $this->assertSame(['O problema dos três corpos'], array_column($sections[0]['books'], 'title'));
        $this->assertSame(['A última da lista', 'Coisa de rico'], array_column($sections[1]['books'], 'title'));
        $this->assertSame('Motivo de 9788556510204', $sections[0]['books'][0]['reason']);
        $this->assertSame('https://www.amazon.com.br/dp/8556510205?tag=livrolog01-20', $sections[0]['books'][0]['amazon_buy_link']);

        $this->assertEquals($left, app(MomentBooks::class)->leftOut()->all());
        $this->artisan('books:moment')->expectsOutput('Fora de /livros-do-momento: 9788584395712 não está no catálogo')->assertSuccessful();
    }

    public function test_robots_and_the_sitemap_see_the_page_only_while_it_has_books(): void
    {
        $robot = ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'];
        $front = config('app.frontend_url');
        $book = $this->book('9788556510204', 'O problema dos <três> corpos');
        $this->book('9788535947908', 'Carregado, sem leitor');
        $this->app->instance(MomentBooks::class, new MomentBooks([$this->item('9788556510204')]));

        $this->travelTo('2027-01-04 12:00:00');
        $this->get('/livros-do-momento', $robot)->assertOk()->assertSee('noindex', false);
        $this->get('/sitemap-1.xml')->assertNotFound();

        $this->travelTo('2027-01-05 12:00:00');
        $this->get('/livros-do-momento', $robot)->assertOk()
            ->assertDontSee('noindex', false)
            ->assertSee('<link rel="canonical" href="'.$front.'/livros-do-momento">', false)
            ->assertSee('<h2>Nas telas</h2>', false)
            ->assertSee($front.'/books/'.$book->id, false)
            ->assertSee('O problema dos &lt;três&gt; corpos', false)
            ->assertSee('tag=livrolog01-20', false)
            ->assertSee('Programa de Associados da Amazon');

        Book::factory()->create();
        preg_match_all('#<loc>(.*?)</loc>#', $this->get('/sitemap-1.xml')->assertOk()->getContent(), $m);
        $this->assertContains($front.'/livros-do-momento', $m[1]);
        $this->assertContains($front.'/books/'.$book->id, $m[1]);
        $this->assertCount(5, $m[1]);
    }

    public function test_the_address_is_nobodys_username(): void
    {
        $this->assertTrue(User::isReservedUsername('Livros-do-Momento'));
    }
}
