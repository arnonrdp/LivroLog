<x-mail::message>
# {{ __('emails.hello', ['name' => $reader->display_name]) }}

{{ __('emails.reminder.body') }}

<x-mail::button :url="config('app.frontend_url').'/add'">
{{ __('emails.reminder.button') }}
</x-mail::button>

{{ __('emails.reminder.import') }} [{{ __('emails.reminder.import-link') }}]({{ config('app.frontend_url') }}/home)

@include('emails.unsubscribe-line')
</x-mail::message>
