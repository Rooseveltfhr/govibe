<!doctype html>
<html lang="{{ $marque->langue }}">
<body style="margin:0;background:#f8fafc;font-family:Arial,sans-serif;color:#0f172a;">
  <div style="max-width:560px;margin:0 auto;padding:28px 18px;">
    <p style="font-weight:bold;color:{{ $marque->estVoadix() ? '#0B6B70' : '#DC2626' }};letter-spacing:.05em;margin:0 0 14px;">{{ $marque->nom() }}</p>
    <div style="background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:22px;">
      <h1 style="font-size:19px;margin:0 0 14px;">{{ $sujet }}</h1>
      @if (filled($nom))
        <p style="font-size:15px;line-height:1.6;">{{ $marque->mot('Bonjour :nom,', ['nom' => $nom]) }}</p>
      @endif
      @foreach ($lignes as $ligne)
        <p style="font-size:15px;line-height:1.6;">{{ $ligne }}</p>
      @endforeach
      @isset ($bouton)
        <p style="margin:22px 0 6px;"><a href="{{ $bouton[1] }}" style="display:inline-block;background:{{ $marque->estVoadix() ? '#FFA62B' : '#DC2626' }};color:{{ $marque->estVoadix() ? '#07262B' : '#fff' }};font-weight:bold;font-size:15px;text-decoration:none;padding:12px 20px;border-radius:8px;">{{ $bouton[0] }}</a></p>
      @endisset
    </div>
  </div>
</body>
</html>
