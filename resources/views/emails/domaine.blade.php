<!doctype html>
<html lang="fr">
<body style="margin:0;background:#f8fafc;font-family:Arial,sans-serif;color:#0f172a;">
  <div style="max-width:560px;margin:0 auto;padding:28px 18px;">
    <p style="font-weight:bold;color:#DC2626;letter-spacing:.05em;margin:0 0 14px;">GOVIBE</p>
    <div style="background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:22px;">
      <h1 style="font-size:19px;margin:0 0 14px;">{{ $sujet }}</h1>
      <p style="font-size:15px;line-height:1.6;">Bonjour {{ $nom }},</p>
      @foreach ($lignes as $ligne)
        <p style="font-size:15px;line-height:1.6;">{{ $ligne }}</p>
      @endforeach
    </div>
  </div>
</body>
</html>
