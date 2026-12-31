<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $titre }} — TAGTOA</title>
    <style>
        body{font-family:system-ui,sans-serif;background:#f8fafc;color:#1e293b;margin:0;display:grid;place-items:center;min-height:100vh}
        .card{background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:28px;width:min(420px,92vw)}
        h1{font-size:1.3rem;margin:0 0 16px}label{display:block;font-size:.85rem;margin:12px 0 4px}
        input{width:100%;box-sizing:border-box;padding:10px;border:1px solid #cbd5e1;border-radius:8px;font-size:1rem}
        button{margin-top:18px;width:100%;padding:11px;border:0;border-radius:8px;background:#2563eb;color:#fff;font-size:1rem;cursor:pointer}
        .err{background:#fef2f2;color:#991b1b;padding:10px;border-radius:8px;margin-bottom:12px;font-size:.9rem}
        .ok{background:#f0fdf4;color:#166534;padding:10px;border-radius:8px;margin-bottom:12px;font-size:.9rem}
        a{color:#2563eb}.foot{margin-top:16px;font-size:.9rem;text-align:center}
    </style>
</head>
<body>
<div class="card">
    <h1>{{ $titre }}</h1>
    @if($errors->any())<div class="err">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif
    @if(session('success'))<div class="ok">{{ session('success') }}</div>@endif
    {{ $slot }}
    <div class="foot"><a href="{{ route('login') }}">{{ __('Se connecter') }}</a></div>
</div>
</body>
</html>
