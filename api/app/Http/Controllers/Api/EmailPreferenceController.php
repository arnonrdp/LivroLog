<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\ReaderMail;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Reached from the signed link in the mail, without signing in
 */
class EmailPreferenceController extends Controller
{
    /**
     * GET only asks: mail scanners open every link, and must not unsubscribe anyone.
     * POST comes from that page's button or straight from the mail client (RFC 8058).
     */
    public function unsubscribe(Request $request, User $user): Response
    {
        app()->setLocale(ReaderMail::localeOf($user));

        if ($request->isMethod('post')) {
            User::whereKey($user->id)->toBase()->update(['emails_unsubscribed_at' => now()]);
        }

        return response()->view('emails.unsubscribe', ['done' => $request->isMethod('post')]);
    }
}
