<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * The site shows what the API answers as it comes, so who reads in Portuguese gets it in Portuguese.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->user('sanctum')?->locale ?: $request->header('Accept-Language');

        if (! str_starts_with(strtolower((string) $locale), 'pt')) {
            return $next($request);
        }

        App::setLocale('pt');
        $response = $next($request);

        // Validation translates its own messages; the ones written in the controllers are in lang/pt.json
        if ($response instanceof JsonResponse && $response->getStatusCode() >= 400 && is_object($data = $response->getData())) {
            foreach (['message', 'error'] as $key) {
                if (is_string($data->$key ?? null) && $data->$key !== '') {
                    $data->$key = __($data->$key);
                }
            }

            $response->setData($data);
        }

        return $response;
    }
}
