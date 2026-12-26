<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __($titre) }} — TAGTOA</title>
    <style>body{font-family:system-ui,sans-serif;max-width:640px;margin:12vh auto;padding:0 20px;color:#1e293b;line-height:1.6}a{color:#2563eb}</style>
</head>
<body>
    <h1>{{ __($titre) }}</h1>
    <p>{{ __('Ce document est en cours de publication. Pour toute question sur vos données ou sur l\'utilisation du service, écrivez-nous.') }}</p>
    @if(config('tagtoa.contact.email'))
        <p><a href="mailto:{{ config('tagtoa.contact.email') }}">{{ config('tagtoa.contact.email') }}</a></p>
    @endif
    <p><a href="{{ url('/') }}">← TAGTOA</a></p>
</body>
</html>
