<!doctype html>
<html lang="{{ app()->getLocale() === 'pt' ? 'pt-BR' : 'en' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('emails.unsubscribe') }} | LivroLog</title>
    <style>
        body { font: 1rem/1.5 system-ui, sans-serif; margin: 15vh auto; max-width: 28rem; padding: 0 1rem; text-align: center }
        button { background: #00695c; border: 0; border-radius: 4px; color: #fff; cursor: pointer; font: inherit; padding: .6rem 1.2rem }
    </style>
</head>
<body>
    <h1>LivroLog</h1>
    @if ($done)
        <p>{{ __('emails.unsubscribe-done') }}</p>
        <p><a href="{{ config('app.frontend_url') }}">livrolog.com</a></p>
    @else
        <p>{{ __('emails.unsubscribe-question') }}</p>
        <form method="post"><button>{{ __('emails.unsubscribe-button') }}</button></form>
    @endif
</body>
</html>
