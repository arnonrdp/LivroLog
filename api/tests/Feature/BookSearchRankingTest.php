<?php

namespace Tests\Feature;

use App\Models\Book;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BookSearchRankingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.amazon.creators_api.enabled' => false, 'services.amazon.pa_api_key' => null]);
    }

    private function google(array ...$volumes): void
    {
        Http::fake(['www.googleapis.com/*' => Http::response(['items' => array_map(fn (array $volume, int $i) => [
            'id' => "google{$i}",
            'volumeInfo' => [
                'title' => $volume[0],
                'authors' => [$volume[1]],
                'language' => $volume[2],
                'industryIdentifiers' => isset($volume[3]) ? [['type' => 'ISBN_13', 'identifier' => $volume[3]]] : [],
            ],
        ], $volumes, array_keys($volumes))])]);
    }

    private function titles(string $query): array
    {
        return array_map(fn (array $book) => "{$book['title']} / {$book['authors']}", $this->getJson('/books?search='.urlencode($query))->assertOk()->json('data'));
    }

    public function test_title_and_author_come_first_in_portuguese(): void
    {
        // What Google gave for real searches, wrong books first
        $this->google(
            ['Estética da Ausência em Vidas Secas', 'Augusto Vasconcelos Neto', 'pt-BR'],
            ['Vidas Secas — Graciliano Ramos (análise de livro)', 'Tomás Rodrigues', 'pt-BR', '9782390801498'],
            ['Angústia', 'Graciliano Ramos', 'pt-BR', '9788501119131'],
            ['Vidas secas', 'Graciliano Ramos', 'es', '9789580471448'],
            ['Vidas secas - Edição Oficial', 'Graciliano Ramos', 'pt-BR', '9788501119148'],
            ['Vidas secas', 'Graciliano Ramos', 'pt-BR', '9786555617924'],
        );

        $titles = $this->titles('Vidas secas Graciliano Ramos');

        $this->assertSame(['Vidas secas / Graciliano Ramos', 'Vidas secas - Edição Oficial / Graciliano Ramos', 'Vidas secas / Graciliano Ramos'], array_slice($titles, 0, 3));
        $this->assertSame('9786555617924', $this->getJson('/books?search=Vidas+secas+Graciliano+Ramos')->json('data.0.isbn'));
        $this->assertCount(6, $titles);
        Http::assertSent(fn (Request $request) => $request['q'] === 'Vidas secas Graciliano Ramos' && $request['orderBy'] === 'relevance');
    }

    public function test_our_catalogue_is_searched_by_title_and_author_together(): void
    {
        $book = Book::factory()->create(['title' => 'Tudo é rio', 'authors' => 'Carla Madeira', 'isbn' => '6555871784', 'language' => 'pt-BR']);
        Book::factory()->create(['title' => 'Véspera', 'authors' => 'Carla Madeira', 'isbn' => '9786555873825']);
        $this->google(['Tudo o que posso te contar', 'Cecilia Madonna Young', 'pt-BR', '9786558471417'], ['Tudo é Rio', 'Carla Madeira', 'pt-BR', '9786555871784']);

        $data = $this->getJson('/books?search='.urlencode('Tudo é rio Carla Madeira'))->json('data');

        // The same edition from Google, with 13 digits, is not repeated
        $this->assertSame([$book->id, null], array_column($data, 'id'));
        $this->assertArrayNotHasKey('language', $data[0]);
        $this->assertSame($book->id, $this->getJson('/books?search=9786555871784')->json('data.0.id'));
    }

    public function test_search_that_was_not_answered_is_not_remembered_as_empty(): void
    {
        Http::fake(['www.googleapis.com/*' => Http::sequence()->push([], 503)->push(['items' => [['id' => 'g1', 'volumeInfo' => ['title' => 'Duna', 'authors' => ['Frank Herbert']]]]])]);

        $this->assertSame([], $this->titles('Duna'));
        $this->assertSame(['Duna / Frank Herbert'], $this->titles('Duna'));
    }
}
