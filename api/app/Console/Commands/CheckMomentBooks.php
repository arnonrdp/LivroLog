<?php

namespace App\Console\Commands;

use App\Services\MomentBooks;
use Illuminate\Console\Command;

class CheckMomentBooks extends Command
{
    protected $signature = 'books:moment';

    protected $description = 'Books of resources/livros-do-momento.json that the page leaves out; each deploy runs it against the catalogue';

    public function handle(MomentBooks $moment): int
    {
        foreach ($moment->leftOut() as $isbn => $reason) {
            $this->line("Fora de /livros-do-momento: {$isbn} {$reason}");
        }

        $this->info('Hoje na página: '.$moment->sections()->sum(fn (array $section) => $section['books']->count()));

        return self::SUCCESS;
    }
}
