<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the day of each reader's last visit, writing at most once a day.
 */
class TrackLastVisit
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $today = now()->toDateString();

        if ($user->last_visit_on !== $today) {
            // Query builder on purpose: updated_at versions the shelf image and must not move
            User::whereKey($user->id)->toBase()->update(['last_visit_on' => $today]);
        }

        return $next($request);
    }
}
