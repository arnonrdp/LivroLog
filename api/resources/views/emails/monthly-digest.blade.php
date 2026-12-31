<x-mail::message>
# {{ __('emails.hello', ['name' => $reader->display_name]) }}

@if ($readTitles)
{{ trans_choice('emails.digest.read', count($readTitles)) }}

@foreach (array_slice($readTitles, 0, 10) as $title)
- {{ $title }}
@endforeach
@if (count($readTitles) > 10)
- {{ __('emails.digest.more', ['count' => count($readTitles) - 10]) }}
@endif
@endif

@if ($addedCount)
{{ trans_choice('emails.digest.added', $addedCount) }}
@endif

<x-mail::button :url="config('app.frontend_url').'/home'">
{{ __('emails.digest.button') }}
</x-mail::button>

@include('emails.unsubscribe-line')
</x-mail::message>
