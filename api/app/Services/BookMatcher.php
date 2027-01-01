<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * Decides whether a search result is the book that was asked for.
 *
 * Search APIs answer "Duna" with "Messias de Duna", study guides and box sets, so no caller
 * may take the first result without asking here.
 */
class BookMatcher
{
    // Another work about the book, or several books sold as one, often credited to the same author
    private const OTHER_WORK = '/\b(quadrinhos|graphic novel|hq|manga|comics?|resumo|resumen|summary|analise|analysis|study guide|guia de (?:estudo|leitura)|roteiro|box|boxset|kit|trilogia|trilogy|colorir)\b/';

    // Enough to tell these languages apart in a synopsis
    private const COMMON_WORDS = [
        'pt' => ['o', 'a', 'os', 'as', 'um', 'uma', 'de', 'do', 'da', 'dos', 'das', 'em', 'no', 'na', 'e', 'é', 'que', 'não', 'com', 'para', 'por', 'seu', 'sua', 'mas', 'ao', 'são', 'ele', 'ela'],
        'en' => ['the', 'a', 'an', 'and', 'of', 'to', 'in', 'is', 'his', 'her', 'with', 'for', 'that', 'on', 'was', 'by', 'from', 'who', 'their', 'as', 'but', 'he', 'she', 'it', 'this'],
        'es' => ['el', 'la', 'los', 'las', 'un', 'una', 'de', 'del', 'en', 'y', 'es', 'que', 'no', 'con', 'para', 'por', 'su', 'sus', 'pero', 'al', 'se', 'lo', 'más'],
        'fr' => ['le', 'la', 'les', 'un', 'une', 'de', 'des', 'du', 'et', 'est', 'dans', 'que', 'qui', 'pour', 'sur', 'avec', 'au', 'son', 'sa', 'ne', 'pas', 'en', 'il', 'elle'],
        'it' => ['il', 'lo', 'la', 'i', 'gli', 'le', 'un', 'una', 'di', 'del', 'della', 'e', 'è', 'che', 'non', 'con', 'per', 'nel', 'suo', 'sua', 'ma', 'ha', 'in'],
        'de' => ['der', 'die', 'das', 'und', 'ist', 'ein', 'eine', 'mit', 'den', 'dem', 'von', 'zu', 'auf', 'nicht', 'sich', 'im', 'für', 'er', 'sie', 'in'],
    ];

    private const NAME_PARTICLES = ['de', 'da', 'do', 'das', 'dos', 'del', 'di', 'du', 'e', 'and', 'van', 'von', 'la', 'le', 'jr', 'junior', 'filho', 'sr'];

    /**
     * The best match among the books of a search, or null when none of them is the right one.
     * The same ISBN wins; then the same title and author, in Portuguese when there is a choice.
     *
     * @param  iterable  $books  Arrays or models with title, subtitle, authors, isbn, language...
     */
    public static function best(iterable $books, string $title, ?string $author, ?string $isbn = null): mixed
    {
        $isbn = self::isbn13($isbn);
        $matches = [];

        foreach ($books as $book) {
            if ($isbn && in_array($isbn, self::isbnsOf($book), true) && self::plausible($book, $title, $author)) {
                return $book;
            }

            $exact = self::sameTitle($title, $book['title'] ?? '', $book['subtitle'] ?? '');
            $extra = $exact ? '' : self::extraWords($title, $book['title'] ?? '', $book['subtitle'] ?? '');

            if ($extra !== null && (self::isBlank($author) || self::sameAuthor($author, $book['authors'] ?? ''))) {
                $matches[] = compact('book', 'exact', 'extra');
            }
        }

        if (array_filter(array_column($matches, 'exact'))) {
            $matches = array_filter($matches, fn (array $match) => $match['exact']);
        } elseif (count(array_unique(array_column($matches, 'extra'))) > 1) {
            // "O Senhor dos Anéis" could be any of the three volumes: no guess
            return null;
        }

        // Without an author, a title that belongs to two people is a coin toss
        if (self::isBlank($author) && ! self::allBySameAuthor(array_column($matches, 'book'))) {
            return null;
        }

        // The very title before the one with a note on the edition
        $order = fn (mixed $book) => [self::isLiteralTitle($title, $book['title'] ?? '', $book['subtitle'] ?? ''), ...self::preference($book)];
        usort($matches, fn (array $a, array $b) => $order($b['book']) <=> $order($a['book']));

        return $matches[0]['book'] ?? null;
    }

    /**
     * The books of a free text search, the one that was asked for first: title and author, then
     * title or author alone, then whatever has most of the words. Portuguese first among equals.
     */
    public static function rank(array $books, string $query): array
    {
        $order = array_map(fn (array $book) => [
            ...self::relevance($book, $query),
            ...self::preference($book),
            self::splitTitle($book['title'] ?? '')[1] === '', // "Vidas secas" before "Vidas secas: edição de luxo"
        ], $books);

        // Stable, so the order of the search itself decides the ties
        uksort($books, fn (int|string $a, int|string $b) => $order[$b] <=> $order[$a]);

        return array_values($books);
    }

    /**
     * Whether a free text search asked for this very book, by its title and maybe its author
     */
    public static function answers(array $book, string $query): bool
    {
        return in_array(self::relevance($book, $query)[0], [2, 3, 4], true);
    }

    /**
     * @return array{int, float} How the query matches, and the share of its words found in the book
     */
    private static function relevance(array $book, string $query): array
    {
        $isbn = self::isbn13($query);

        if ($isbn) {
            return [in_array($isbn, self::isbnsOf($book), true) ? 5 : 0, 0];
        }

        $title = $book['title'] ?? '';
        $names = self::names($book['authors'] ?? '');
        $wanted = self::normalizeTitle($query);
        $words = self::names($query);
        $found = array_filter($words, fn (string $word) => self::contains([...self::names($title.' '.($book['subtitle'] ?? '')), ...$names], [$word]));
        $share = $words ? count($found) / count($words) : 0;

        if (self::isOtherWork($query, $title)) {
            return [0, $share];
        }

        [$main, $extra] = self::splitTitle($title);

        foreach ([$main => self::isEditionNote($extra) ? 4 : 3, self::normalizeTitle($title) => 4] as $candidate => $score) {
            $candidate = (string) $candidate; // "1984" is an integer as a key

            if ($candidate === '' || ! preg_match('/^(.* )?'.$candidate.'( .*)?$/', $wanted, $rest)) {
                continue;
            }

            $rest = self::names(($rest[1] ?? '').' '.($rest[2] ?? ''));

            if ($rest && self::contains($names, $rest)) {
                return [$score, $share];
            }
        }

        return [$wanted === self::normalizeTitle($title) ? 2 : 1, $share];
    }

    /**
     * Same title, whatever the accents, case, punctuation, leading article and notes in parentheses or on the
     * edition: "Pai Rico, Pai Pobre - Edição de 20 anos" is the one that was asked for, not a sequel of it.
     */
    public static function sameTitle(string $wanted, string $title, ?string $subtitle = null): bool
    {
        if (self::isOtherWork($wanted, "$title $subtitle") || self::differentVolumes($wanted, "$title: $subtitle")) {
            return false;
        }

        [$main, $rest] = self::splitTitle("$title: $subtitle");

        return self::isLiteralTitle($wanted, $title, $subtitle)
            || ($main !== '' && $main === self::normalizeTitle($wanted) && preg_match('/^(nova |\d+a? )?(edicao|edition|ed)\b/', $rest));
    }

    private static function isLiteralTitle(string $wanted, string $title, ?string $subtitle): bool
    {
        $wanted = self::normalizeTitle($wanted);

        return $wanted !== '' && in_array($wanted, [self::normalizeTitle($title), self::normalizeTitle("$title $subtitle")], true);
    }

    /**
     * Whether the people are the same, in any order ("Assis, Machado de") and spelling
     * ("Dostoyevsky"). Translators in the list do not get in the way.
     */
    public static function sameAuthor(string $wanted, ?string $authors): bool
    {
        $wantedNames = self::names($wanted);
        $names = self::names((string) $authors);

        if (! $wantedNames || ! $names) {
            return false;
        }

        // Single letters are initials: they help below, but alone they are nobody
        $long = fn (array $names) => array_values(array_filter($names, fn (string $name) => strlen($name) > 1));

        if (self::contains($long($names), $long($wantedNames)) || self::contains($long($wantedNames), $long($names))) {
            return true;
        }

        // Leo Tolstoy, Liev Tolstói
        $surname = end($wantedNames);
        $others = array_filter($names, fn (string $name) => ! self::sameName($name, $surname));

        return count($wantedNames) > 1
            && count($others) < count($names)
            && in_array($wantedNames[0][0], array_map(fn (string $name) => $name[0], $others), true);
    }

    /**
     * The ISBN as 13 digits, or null when it is not a valid one.
     */
    public static function isbn13(?string $isbn): ?string
    {
        // Letters are not stripped: what is left of an ASIN or of "UOM:39015..." may look like an ISBN
        $isbn = strtoupper(preg_replace('/[\s\-="\'.]/', '', (string) $isbn));

        if (preg_match('/^\d{9}[\dX]$/', $isbn)) {
            $sum = 0;
            foreach (str_split($isbn) as $i => $digit) {
                $sum += (10 - $i) * ($digit === 'X' ? 10 : (int) $digit);
            }

            return $sum % 11 === 0 ? self::withCheckDigit('978'.substr($isbn, 0, 9)) : null;
        }

        return preg_match('/^97[89]\d{10}$/', $isbn) && self::withCheckDigit(substr($isbn, 0, 12)) === $isbn ? $isbn : null;
    }

    /**
     * Whether two records are the same edition
     */
    public static function sameIsbn(mixed $a, mixed $b): bool
    {
        return array_intersect(self::isbnsOf($a), self::isbnsOf($b)) !== [];
    }

    /**
     * The ways the same ISBN may be stored: 13 digits and, for the 978 ones, 10.
     */
    public static function isbnForms(?string $isbn): array
    {
        $isbn13 = self::isbn13($isbn);

        if (! $isbn13 || ! str_starts_with($isbn13, '978')) {
            return array_filter([$isbn13]);
        }

        $nine = substr($isbn13, 3, 9);
        $sum = 0;
        foreach (str_split($nine) as $i => $digit) {
            $sum += (10 - $i) * (int) $digit;
        }
        $check = (11 - $sum % 11) % 11;

        return [$isbn13, $nine.($check === 10 ? 'X' : $check)];
    }

    /**
     * Amazon answers "Português" or "Portuguese" and Google "pt-BR"; the catalogue keeps codes.
     */
    public static function languageCode(?string $language): ?string
    {
        $name = Str::lower(Str::ascii((string) $language));

        foreach (['portug' => 'pt-BR', 'ingl' => 'en', 'engl' => 'en', 'espa' => 'es', 'span' => 'es', 'fran' => 'fr', 'fren' => 'fr', 'ital' => 'it', 'alem' => 'de', 'germ' => 'de', 'japo' => 'ja', 'japa' => 'ja'] as $start => $code) {
            if (str_starts_with($name, $start)) {
                return $code;
            }
        }

        return $name === '' ? null : mb_substr((string) $language, 0, 10);
    }

    public static function isPortuguese(?string $language): bool
    {
        return str_starts_with(strtolower(self::languageCode($language) ?? ''), 'pt');
    }

    /**
     * The language of a book as a code. Google calls "en" some Brazilian books that are in Portuguese. Their synopsis is
     * not enough to tell, since books in English published in Brazil have it in Portuguese too: the title has to agree.
     */
    public static function languageOf(mixed $book): ?string
    {
        $label = self::languageCode($book['language'] ?? null);

        return ! self::isPortuguese($label) && self::isBrazilian($book)
            && self::textLanguage($book['description'] ?? null) === 'pt' && self::isTitleInPortuguese((string) ($book['title'] ?? '')) ? 'pt-BR' : $label;
    }

    // ponytail: "Verity" says nothing and keeps the label; a list of names would be needed to know better
    private static function isTitleInPortuguese(string $title): bool
    {
        $title = Str::lower(preg_replace('/\([^)]*\)/u', ' ', $title));

        return ! preg_match('/\b(the|of|and|to|in|is|with|for|from|my|you|it|el|la|los|las|y|del|en|una|con|le|les|et|du|il|di)\b/u', $title)
            && preg_match('/[ãõçáâêíóôú]|\b(o|os|um|uma|de|da|dos|das|em|na|e|que|com|para|por|seu|sua|ao)\b|(eia|inho|inha|dade|eiro|eira|agem)\b/u', $title);
    }

    /**
     * The format that the title itself tells: "(Capa Dura)", "Edição de bolso", "Pocket". In "Oráculo de Bolso" and
     * in "A Pocket Full of Rye" it is not about the format.
     */
    public static function formatInTitle(?string $title): ?string
    {
        foreach (preg_split('/[()\[\]:|]|\s[-–—]\s/u', (string) $title) as $part) {
            $part = self::normalize($part);

            if (preg_match('/\bcapa dura\b/', $part)) {
                return 'hardcover';
            }

            if (preg_match('/\b(edicao|ed|livro|colecao|versao|formato) (de )?(bolso|pocket)\b|\bpocket edition\b|\bl pm pocket\b|^(de )?bolso$|^pocket$/', $part)) {
                return 'pocket';
            }
        }

        return null;
    }

    /**
     * Amazon's name of a binding as one of our formats
     */
    public static function formatOfBinding(?string $binding): ?string
    {
        return match (true) {
            (bool) preg_match('/mass market|bolso|pocket/i', (string) $binding) => 'pocket',
            (bool) preg_match('/hardcover|library binding|capa dura/i', (string) $binding) => 'hardcover',
            (bool) preg_match('/paperback|capa (comum|mole)|brochura/i', (string) $binding) => 'paperback',
            (bool) preg_match('/kindle|e-?book/i', (string) $binding) => 'ebook',
            (bool) preg_match('/audio/i', (string) $binding) => 'audiobook',
            default => null,
        };
    }

    /**
     * Whether a text may go with a book in that language. Google has English synopses in records that it calls "pt-BR",
     * so the text itself decides, and the label only when the text is too short to tell.
     */
    public static function isInLanguage(?string $text, ?string $language, ?string $label = null): bool
    {
        $code = fn (?string $language) => substr(strtolower(self::languageCode($language) ?? ''), 0, 2);
        $actual = self::textLanguage($text) ?? $code($label);

        return $actual === '' || $code($language) === '' || $actual === $code($language);
    }

    /**
     * Whether the record of a Brazilian book came with the synopsis of the original. Google also calls "pt-BR"
     * books that are in English, and there the synopsis is right and the label is wrong, so the ISBN has to agree.
     */
    public static function hasForeignSynopsis(array $book): bool
    {
        return self::isBrazilian($book) && ! self::isInLanguage($book['description'] ?? null, $book['language'] ?? null);
    }

    private static function textLanguage(?string $text): ?string
    {
        preg_match_all('/\p{L}+/u', Str::lower(strip_tags((string) $text)), $words);
        $hits = array_map(fn (array $common) => count(array_intersect($words[0], $common)), self::COMMON_WORDS);
        arsort($hits);
        [$most, $second] = array_values($hits);

        // ponytail: six languages; the share keeps the others, like Dutch, from passing for one of them
        return $most >= 4 && $most > $second && $most >= 0.15 * count($words[0]) ? array_key_first($hits) : null;
    }

    /**
     * Published in Brazil, going by the ISBN
     */
    public static function isBrazilian(mixed $book): bool
    {
        return (bool) preg_grep('/^978(65|85)/', self::isbnsOf($book));
    }

    /**
     * From Portugal, which Google also calls "pt-BR", or in another language. An edition without an ISBN gets the benefit of the doubt.
     */
    public static function isForeignEdition(mixed $book): bool
    {
        return ! self::isBrazilian($book)
            && (self::isbnsOf($book) !== [] || (! self::isBlank($book['language'] ?? null) && ! self::isPortuguese($book['language'])));
    }

    public static function normalize(?string $text): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii((string) $text))));
    }

    private static function normalizeTitle(string $title): string
    {
        $title = self::normalize(preg_replace('/\([^)]*\)|\[[^\]]*\]/u', ' ', $title));

        return preg_replace('/^(o|a|os|as|um|uma|the|an|el|los|las) (?=.)/', '', $title);
    }

    /**
     * What one title has after the other ends, for "Sapiens" and "Sapiens: Uma breve história".
     * Null when neither is the beginning of the other.
     */
    private static function extraWords(string $wanted, string $title, ?string $subtitle): ?string
    {
        $full = "$title: $subtitle";

        if (self::isOtherWork($wanted, $full) || self::differentVolumes($wanted, $full)) {
            return null;
        }

        [$wantedMain, $wantedRest] = self::splitTitle($wanted);
        [$main, $rest] = self::splitTitle($full);

        // Two different subtitles are two books: "Duna: Livro um" and "Duna: Messias"
        if ($wantedMain === '' || $wantedMain !== $main || ($wantedRest !== '' && $rest !== '')) {
            return null;
        }

        return self::isEditionNote($rest) ? '' : $wantedRest.$rest;
    }

    /**
     * Whether two books are surely editions of the same work: '' if so, or the subtitle that only one of them has,
     * which decides nothing when there are several. Null if they are not, or if there is any doubt.
     */
    public static function sameWork(mixed $a, mixed $b): ?string
    {
        // An adaptation is signed first by who adapted it
        if (! self::sameFirstAuthor($a['authors'] ?? null, $b['authors'] ?? null)) {
            return null;
        }

        // A volume of a comic seldom has its number in the title
        if (preg_match('/Comics & Graphic|Quadrinhos/i', json_encode([$a['categories'] ?? null, $b['categories'] ?? null], JSON_UNESCAPED_SLASHES))) {
            return null;
        }

        [$fullA, $fullB] = array_map(fn (mixed $book) => trim(($book['title'] ?? '').': '.($book['subtitle'] ?? ''), ': '), [$a, $b]);
        $adapted = fn (string $title) => preg_match('/\b(concis|resumid|adaptad|adaptacao|infantil|juvenil|jovens|young readers)/', self::normalize($title));

        $series = array_filter([self::volumeOf($fullA, true), self::volumeOf($fullB, true)]);

        if ($adapted($fullA) !== $adapted($fullB) || count(array_unique($series)) > 1 || self::volumeOf($fullA, false) !== self::volumeOf($fullB, false)
            || self::differentVolumes($fullA, $fullB) || self::differentVolumes($fullB, $fullA)) {
            return null;
        }

        if (self::sameTitle($fullA, $b['title'] ?? '', $b['subtitle'] ?? '') || self::sameTitle($fullB, $a['title'] ?? '', $a['subtitle'] ?? '')) {
            return '';
        }

        // "Edição de bolso" and "Edição comentada" are not the subtitles of two books
        [[$mainA, $restA], [$mainB, $restB]] = [self::splitTitle($fullA), self::splitTitle($fullB)];

        if ($mainA !== '' && $mainA === $mainB && self::isEditionNote($restA) && self::isEditionNote($restB) && ! self::isOtherWork($fullA, $fullB)) {
            return '';
        }

        return self::extraWords($fullA, $b['title'] ?? '', $b['subtitle'] ?? '');
    }

    /**
     * The work_id of the books that are surely editions of the same work as this one, if it is a single one
     *
     * @param  iterable<mixed>  $others
     */
    public static function workOf(mixed $book, iterable $others): int|string|null
    {
        $works = $subtitles = [];

        foreach ($others as $other) {
            $subtitle = self::sameWork($book, $other);

            if ($subtitle !== null) {
                $works[$other['work_id']] = true;
                $subtitles[$subtitle] = true;
            }
        }

        unset($subtitles['']);

        // "Duna" could be "Duna: Messias" or "Duna: Herdeiras"
        return count($works) === 1 && count($subtitles) < 2 ? array_key_first($works) : null;
    }

    public static function mainTitle(string $title): string
    {
        return self::splitTitle($title)[0];
    }

    private static function sameFirstAuthor(?string $a, ?string $b): bool
    {
        $first = function (?string $authors) {
            $parts = explode(',', (string) $authors);

            // "Tolkien, J.R.R." is one person
            return count(self::names($parts[0])) > 1 ? $parts[0] : implode(' ', array_slice($parts, 0, 2));
        };

        return self::sameAuthor($first($a), $first($b)) || self::sameAuthor($first($b), $first($a));
    }

    /**
     * "Parts I & II", "vol. 2", "(Diário de um Banana 10)". The first one is the same as none.
     */
    private static function volumeOf(string $title, bool $ofSeries): string
    {
        $main = self::mainTitle($title);
        $title = Str::lower(Str::ascii($title));

        // In "Messias de Duna (Duna, #2)" the title already tells which one it is; in "Duna (Duna, #2)" it does not
        $title = $ofSeries ? $title : preg_replace_callback('/\(([^)]*)\)/', function (array $note) use ($main) {
            $series = self::normalize(preg_replace('/\b(parts?|partes?|vol(ume)?|tomo|livro|book)\b|\d/', '', $note[1]));

            return $series === '' || str_contains($series, $main) ? $note[0] : '';
        }, $title);

        preg_match_all('/\b(?:parts?|partes?|vol(?:ume)?|tomo|livro|book|band)\b\.?\s*((?:[ivx]+|\d+)(?:\s*(?:&|e|and|-|a)\s*(?:[ivx]+|\d+)\b)*)(?![a-z])/', $title, $parts);
        preg_match_all('/\([^)]*?\W#?(\d{1,2})\)/', $title, $series);
        preg_match_all('/\b[ivx]+\b|\d+/', implode(' ', [...$parts[1], ...$series[1]]), $numbers);

        $roman = array_flip(['', 'i', 'ii', 'iii', 'iv', 'v', 'vi', 'vii', 'viii', 'ix', 'x']);
        $numbers = implode(' ', array_unique(array_map(fn (string $number) => $roman[$number] ?? (int) $number, $numbers[0])));

        return $numbers === '1' ? '' : $numbers;
    }

    /**
     * Main title and subtitle, both normalized.
     */
    private static function splitTitle(string $title): array
    {
        $title = preg_replace('/\([^)]*\)|\[[^\]]*\]/u', ' ', $title);
        $parts = preg_split('/\s*:\s*|\s+[-–—|]\s+/u', $title, 2);

        return [self::normalizeTitle($parts[0]), self::normalize($parts[1] ?? '')];
    }

    /**
     * "Edição comemorativa", "Vencedor Jabuti 2021": the same book in another cover
     */
    private static function isEditionNote(string $text): bool
    {
        return (bool) preg_match('/\b(edicao|edition|vencedor|ed)\b/', $text);
    }

    private static function isOtherWork(string $wanted, string $title): bool
    {
        return (bool) preg_match(self::OTHER_WORK, self::normalize($title)) !== (bool) preg_match(self::OTHER_WORK, self::normalize($wanted));
    }

    private static function differentVolumes(string $a, string $b): bool
    {
        // Google has the second "Persépolis" as title "Persépolis" and subtitle "2"
        if (preg_match('/:\s*0*([2-9]|[1-9]\d)\s*$/', $b, $number) && ! preg_match("/\b0*{$number[1]}\b/", $a)) {
            return true;
        }

        [$a, $b] = array_map(
            fn (string $title) => preg_match('/(?:\b(?:vol|volume|livro|book|tomo|parte|part)\b\W*|#)0*(\d{1,2})\b/', Str::lower(Str::ascii($title)), $match) ? $match[1] : null,
            [$a, $b],
        );

        return $a !== null && $b !== null && $a !== $b;
    }

    /**
     * Skoob and Google have wrong ISBNs, so the same ISBN or ASIN needs one more thing in common.
     */
    public static function plausible(mixed $book, string $title, ?string $author): bool
    {
        if (self::isBlank($author) || self::isBlank($book['authors'] ?? null) || self::sameAuthor($author, $book['authors'])) {
            return true;
        }

        $words = fn (string $text) => array_filter(explode(' ', self::normalize($text)), fn (string $word) => strlen($word) > 3);

        return (bool) array_intersect($words($title), $words($book['title'] ?? ''));
    }

    /**
     * @return string[] With 13 digits. Without an ISBN the ASIN tells it: for a printed book it is the ISBN-10. Not for a
     *                  book from Google, whose ASIN was looked up by title and may be of another edition.
     */
    public static function isbnsOf(mixed $book): array
    {
        $isbns = array_filter(array_map(self::isbn13(...), [$book['isbn'] ?? null, $book['isbn_13'] ?? null, $book['isbn_10'] ?? null]));

        return $isbns || ! empty($book['google_id']) ? $isbns : array_filter([self::isbn13($book['amazon_asin'] ?? null)]);
    }

    /**
     * Among editions of one book: Portuguese, then Brazilian (ISBN 978-65 or 978-85), then with a cover
     */
    private static function preference(mixed $book): array
    {
        $isbns = self::isbnsOf($book);

        return [
            self::isPortuguese($book['language'] ?? null),
            self::isBrazilian($book),
            ! self::isBlank($book['thumbnail'] ?? null),
            $isbns !== [],
        ];
    }

    private static function allBySameAuthor(array $books): bool
    {
        $authors = array_values(array_filter(array_map(fn (mixed $book) => (string) ($book['authors'] ?? ''), $books), fn (string $author) => ! self::isBlank($author)));

        foreach ($authors as $author) {
            if (! self::sameAuthor($authors[0], $author)) {
                return false;
            }
        }

        return true;
    }

    private static function names(string $authors): array
    {
        return array_values(array_diff(array_filter(explode(' ', self::normalize($authors))), self::NAME_PARTICLES));
    }

    private static function contains(array $names, array $wanted): bool
    {
        foreach ($wanted as $name) {
            if (! array_filter($names, fn (string $other) => self::sameName($name, $other))) {
                return false;
            }
        }

        return $wanted !== [];
    }

    private static function sameName(string $a, string $b): bool
    {
        similar_text($a, $b, $percent);

        return $a === $b || (min(strlen($a), strlen($b)) > 3 && $percent >= 80);
    }

    private static function withCheckDigit(string $twelve): string
    {
        $sum = 0;
        foreach (str_split($twelve) as $i => $digit) {
            $sum += (int) $digit * ($i % 2 ? 3 : 1);
        }

        return $twelve.((10 - $sum % 10) % 10);
    }

    private static function isBlank(?string $text): bool
    {
        return self::normalize($text) === '';
    }
}
