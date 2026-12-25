<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('Page introuvable') }} — TAGTOA</title>
    <style>
        *{box-sizing:border-box}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f4f4f5;color:#111}
        .box{max-width:460px;width:100%;background:#fff;border:1px solid rgba(0,0,0,.12);border-radius:16px;padding:36px 28px;text-align:center}
        .code{font-size:56px;font-weight:800;color:#239406;line-height:1}
        h1{font-size:22px;margin:14px 0 8px}
        p{color:#555;line-height:1.5;margin:0 0 22px}
        a{display:inline-block;background:#2cb809;color:#fff;text-decoration:none;font-weight:700;padding:12px 24px;border-radius:10px}
        a:focus-visible{outline:3px solid #111;outline-offset:2px}
    </style>
</head>
<body>
    <main class="box" role="main">
        <div class="code" aria-hidden="true">404</div>
        <h1>{{ __('Page introuvable') }}</h1>
        <p>{{ __("Cette page n'existe pas ou n'est plus disponible. Vérifiez l'adresse, ou revenez à l'accueil.") }}</p>
        <a href="{{ url('/') }}">{{ __("Retour à l'accueil") }}</a>
    </main>
</body>
</html>
