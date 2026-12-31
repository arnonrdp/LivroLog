<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\GoodReadsImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class GoodReadsImportController extends Controller
{
    /**
     * Upload and process a GoodReads CSV file.
     */
    public function store(Request $request, GoodReadsImportService $importer): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'file' => 'required|file|mimes:csv|max:10240', // Max 10MB
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $file = $request->file('file');

        // Parse CSV
        $csvData = $this->parseCsv($file);

        if (! $csvData['valid']) {
            return response()->json([
                'message' => 'Invalid CSV format',
                'error' => $csvData['error'],
            ], 422);
        }

        // Process books
        $stats = [
            'total' => count($csvData['data']),
            'imported' => 0,
            'skipped' => 0,
            'failed' => 0,
        ];

        foreach ($csvData['data'] as $row) {
            $stats[$importer->importRow($request->user(), $row)]++;
        }

        return response()->json([
            'message' => 'Import completed',
            'stats' => $stats,
        ]);
    }

    /**
     * Parse CSV file
     */
    private function parseCsv($file): array
    {
        $handle = fopen($file->getRealPath(), 'r');

        if ($handle === false) {
            return ['valid' => false, 'error' => 'Could not open file'];
        }

        $headers = fgetcsv($handle);

        if ($headers === false) {
            fclose($handle);

            return ['valid' => false, 'error' => 'Could not read CSV headers'];
        }

        // Required columns
        $requiredColumns = ['Title', 'Author'];
        $missingColumns = array_diff($requiredColumns, $headers);

        if (! empty($missingColumns)) {
            fclose($handle);

            return [
                'valid' => false,
                'error' => 'Missing required columns: '.implode(', ', $missingColumns),
            ];
        }

        // Read data
        $data = [];
        while (($row = fgetcsv($handle)) !== false) {
            if (count($row) === count($headers)) {
                $data[] = array_combine($headers, $row);
            }
        }

        fclose($handle);

        return ['valid' => true, 'data' => $data];
    }
}
