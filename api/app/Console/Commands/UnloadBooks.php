<?php

namespace App\Console\Commands;

use App\Models\Book;
use App\Models\Work;
use Illuminate\Console\Command;

class UnloadBooks extends Command
{
    protected $signature = 'books:unload {batch : Name given to books:load} {--write : Delete the books. Without it, only tells how many}';

    protected $description = 'Undo a books:load, except for the books that someone has on a shelf or has reviewed';

    public function handle(): int
    {
        $batch = Book::where('batch', $this->argument('batch'));
        // One statement: a book added to a shelf meanwhile is not taken from its reader
        $unused = (clone $batch)->whereDoesntHave('users')->whereDoesntHave('reviews');

        $total = $batch->count();
        $deleted = $this->option('write') ? $unused->delete() : $unused->count();

        if ($this->option('write')) {
            Work::whereDoesntHave('books')->delete();
        }

        $this->info($deleted.($this->option('write') ? ' deleted' : ' would be deleted').', '.($total - $deleted).' kept');

        return Command::SUCCESS;
    }
}
