<?php

namespace App\Services;

use App\Models\Book;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The books of /livros-do-momento, from resources/livros-do-momento.json. Each one shows from "de" to "ate", in Brasília
 */
class MomentBooks
{
    public const SECTIONS = ['nas-telas' => 'Nas telas', 'chegando' => 'Chegando às livrarias', 'mais-vendidos' => 'Mais vendidos'];

    /** @param  array<int, array{secao: string, isbn: string, motivo: string, de: string, ate: string}>|null  $list */
    public function __construct(private ?array $list = null)
    {
        $this->list ??= json_decode(file_get_contents(resource_path('livros-do-momento.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * What is on today, without the sections that have nothing
     *
     * @return Collection<int, array{title: string, books: Collection<int, array<string, mixed>>}>
     */
    public function sections(): Collection
    {
        $today = $this->today();
        $books = collect($this->list)->where('de', '<=', $today)->where('ate', '>=', $today)
            ->map(fn (array $item) => [...$item, 'book' => Book::withIsbn($item['isbn'])->first()])
            ->reject(fn (array $item) => $this->missing($item['book']) !== null);

        return collect(self::SECTIONS)->map(fn (string $title, string $key) => [
            'title' => $title,
            'books' => $books->where('secao', $key)
                // By title, so that nobody reads the best sellers as a ranking
                ->when($key === 'mais-vendidos', fn (Collection $items) => $items->sortBy(fn (array $item) => Str::lower(Str::ascii($item['book']->title))))
                ->map(fn (array $item) => [
                    ...$item['book']->only(['id', 'work_id', 'title', 'authors', 'language', 'isbn', 'amazon_asin', 'thumbnail']),
                    // Brazilian editions, which only this store has
                    'amazon_buy_link' => collect($item['book']->amazon_links)->firstWhere('region', 'BR')['url'],
                    'reason' => $item['motivo'],
                ])->values(),
        ])->filter(fn (array $section) => $section['books']->isNotEmpty())->values();
    }

    /**
     * What the page cannot show, today or later: ISBN => reason
     *
     * @return Collection<string, string>
     */
    public function leftOut(): Collection
    {
        return collect($this->list)->where('ate', '>=', $this->today())
            ->mapWithKeys(fn (array $item) => [$item['isbn'] => $this->missing(Book::withIsbn($item['isbn'])->first())])
            ->filter();
    }

    private function missing(?Book $book): ?string
    {
        return match (true) {
            ! $book => 'não está no catálogo',
            ! $book->amazon_asin => 'sem ASIN',
            ! $book->thumbnail => 'sem capa',
            default => null,
        };
    }

    private function today(): string
    {
        return now('America/Sao_Paulo')->toDateString();
    }
}
