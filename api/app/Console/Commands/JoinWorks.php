<?php

namespace App\Console\Commands;

use App\Models\Book;
use App\Models\Work;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class JoinWorks extends Command
{
    protected $signature = 'works:join
        {file : One JSON array per line, with the ids of the books that are editions of the same work}
        {--write : Join them. Without it, only tells what would be joined}';

    protected $description = 'Put books that were checked to be editions of the same work together';

    public function handle(): int
    {
        $lines = is_readable($this->argument('file')) ? file($this->argument('file'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
        $groups = array_map(fn (string $line) => json_decode($line, true), $lines);
        $works = Book::pluck('work_id', 'id');

        $ids = array_merge([], ...array_filter($groups, is_array(...)));
        $unknown = array_filter($ids, fn (mixed $id) => ! is_string($id) || ! $works->get($id));

        if (! $groups || in_array(false, array_map(is_array(...), $groups), true) || $unknown || count($ids) !== count(array_unique($ids))) {
            $this->error('Nothing done: the file must have arrays of ids of books, each only once. Unknown: '.(implode(', ', array_map(json_encode(...), $unknown)) ?: 'none'));

            return Command::FAILURE;
        }

        $joined = 0;

        DB::transaction(function () use ($groups, $works, &$joined) {
            foreach ($groups as $ids) {
                $theirs = $works->only($ids)->unique()->sort()->values();

                if ($theirs->count() < 2) {
                    continue;
                }

                $joined++;

                if ($this->option('write')) {
                    // All the books of those works, so that none is left behind in a work that is gone
                    Book::whereIn('work_id', $theirs)->toBase()->update(['work_id' => $theirs[0]]);
                    Work::whereIn('id', $theirs->slice(1))->delete();
                }
            }
        });

        $this->info($joined.($this->option('write') ? ' joined' : ' would be joined').', '.Work::count().' works for '.$works->count().' books');

        return Command::SUCCESS;
    }
}
