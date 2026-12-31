<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ImportGoodReadsBooks;
use App\Models\GoodReadsImport;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;

class GoodReadsImportController extends Controller
{
    private const REQUIRED_COLUMNS = ['Title', 'Author'];

    // Only what the import reads is stored; Private Notes and the rest never leave the request
    private const COLUMNS = [...self::REQUIRED_COLUMNS, 'ISBN', 'ISBN13', 'My Rating', 'Date Read', 'Exclusive Shelf', 'My Review', 'Spoiler', 'Subtitle', 'Publisher', 'Number of Pages', 'Year Published', 'Original Publication Year'];

    private const MAX_LINES = 200;

    /**
     * Queue the import of a GoodReads CSV file or of a pasted list of books.
     *
     * @OA\Post(
     *     path="/user/goodreads-imports",
     *     summary="Start importing a GoodReads CSV or a pasted list",
     *     description="A line of the list that matches no book, or more than one, is not guessed: it comes back in failed_titles.",
     *     tags={"Books"},
     *     security={{"bearerAuth": {}}},
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\MediaType(
     *             mediaType="multipart/form-data",
     *
     *             @OA\Schema(
     *
     *                 @OA\Property(property="file", type="string", format="binary", description="Required without list"),
     *                 @OA\Property(property="list", type="string", example="Torto Arado - Itamar Vieira Junior", description="One title per line, up to 200, with the author after a dash if known"),
     *                 @OA\Property(property="reading_status", type="string", enum={"want_to_read","reading","read","abandoned","on_hold","re_reading"}, description="For every book of the list")
     *             )
     *         )
     *     ),
     *
     *     @OA\Response(response=202, description="Import queued", @OA\JsonContent(@OA\Property(property="import", ref="#/components/schemas/GoodReadsImport"))),
     *     @OA\Response(response=409, description="Another import is still running"),
     *     @OA\Response(response=422, description="Invalid file")
     * )
     */
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            // A CSV with long reviews is often detected as plain text
            'file' => 'required_without:list|file|mimes:csv,txt|max:10240', // Max 10MB
            'list' => ['required_without:file', 'string', 'max:20000', function (string $attribute, mixed $value, \Closure $fail) {
                $lines = is_string($value) ? count($this->parseList($value, '')) : 0;

                if ($lines < 1 || $lines > self::MAX_LINES) {
                    $fail('The list must have from 1 to '.self::MAX_LINES.' titles.');
                }
            }],
            'reading_status' => 'required_with:list|in:want_to_read,reading,read,abandoned,on_hold,re_reading',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $current = $this->latestImport($request->user());

        if ($current?->active) {
            return response()->json([
                'message' => 'Another import is still running',
                'import' => $current,
            ], 409);
        }

        $csvData = $request->hasFile('file')
            ? $this->parseCsv($request->file('file'))
            : ['valid' => true, 'data' => $this->parseList($request->input('list'), $request->input('reading_status'))];

        if (! $csvData['valid']) {
            return response()->json([
                'message' => 'Invalid CSV format',
                'error' => $csvData['error'],
            ], 422);
        }

        $import = $request->user()->goodreadsImports()->create([
            'rows' => $csvData['data'],
            'total' => count($csvData['data']),
        ]);

        ImportGoodReadsBooks::dispatch($import);

        return response()->json(['import' => $import], 202);
    }

    /**
     * Progress of the user's most recent import.
     *
     * @OA\Get(
     *     path="/user/goodreads-imports/latest",
     *     summary="Get the progress of the latest GoodReads import",
     *     tags={"Books"},
     *     security={{"bearerAuth": {}}},
     *
     *     @OA\Response(response=200, description="Latest import, null when there is none", @OA\JsonContent(@OA\Property(property="import", ref="#/components/schemas/GoodReadsImport")))
     * )
     */
    public function latest(Request $request): JsonResponse
    {
        return response()->json(['import' => $this->latestImport($request->user())]);
    }

    /**
     * Polled every few seconds, so it leaves out the rows, which can be megabytes
     */
    private function latestImport(User $user): ?GoodReadsImport
    {
        return $user->goodreadsImports()
            ->select(['id', 'user_id', 'total', 'processed', 'imported', 'skipped', 'failed', 'postponed', 'failed_titles', 'updated_at'])
            ->latest('id')
            ->first();
    }

    /**
     * "Torto Arado - Itamar Vieira Junior", one per line, as rows of the CSV. "Pasted" keeps the
     * line as it was written, to give it back when the book is not found.
     */
    private function parseList(string $list, string $status): array
    {
        $rows = [];

        foreach (preg_split('/\R/u', $list) ?: [] as $line) {
            // Bullets and "1." of a numbered list, but not the title "1984"
            $line = trim(preg_replace('/^\s*(?:[-–—•*·]|\d{1,3}[.)])\s+/u', '', $line));

            if (! preg_match('/[\p{L}\p{N}]/u', $line)) {
                continue;
            }

            // The last dash: "Sapiens - Uma breve história - Yuval Noah Harari"
            [$title, $author] = preg_match('/^(.*\S)(?:\s+[-–—]\s+|\s*\t\s*)(\S.*)$/u', $line, $parts) ? [$parts[1], $parts[2]] : [$line, ''];

            $rows[] = ['Title' => $title, 'Author' => $author, 'Exclusive Shelf' => $status, 'Pasted' => $line];
        }

        return $rows;
    }

    /**
     * Parse CSV file
     */
    private function parseCsv(UploadedFile $file): array
    {
        $contents = $file->getContent();

        // Spreadsheet apps re-save CSVs with a BOM or in the Windows charset
        if (! mb_check_encoding($contents, 'UTF-8')) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');
        }

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, preg_replace('/^\xEF\xBB\xBF/', '', $contents));
        rewind($handle);

        // No escape character: a review ending in a backslash would swallow the next columns
        $headers = fgetcsv($handle, escape: '');

        if ($headers === false) {
            return ['valid' => false, 'error' => 'Could not read CSV headers'];
        }

        $headers = array_map(fn (?string $header) => trim((string) $header), $headers);
        $missingColumns = array_diff(self::REQUIRED_COLUMNS, $headers);

        if (! empty($missingColumns)) {
            return [
                'valid' => false,
                'error' => 'Missing required columns: '.implode(', ', $missingColumns),
            ];
        }

        $data = [];
        while (($row = fgetcsv($handle, escape: '')) !== false) {
            if ($row === [null]) {
                continue; // blank line
            }

            $row = array_combine($headers, array_slice(array_pad($row, count($headers), ''), 0, count($headers)));
            $data[] = array_intersect_key($row, array_flip(self::COLUMNS));
        }

        fclose($handle);

        return ['valid' => true, 'data' => $data];
    }
}
