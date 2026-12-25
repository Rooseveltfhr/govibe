@extends('portail.layout')
@section('titre', 'Nouveau mot de passe')

@section('contenu')
<div class="pf-auth">
  <div class="pf-auth-tete"><h1>Nouveau mot de passe</h1><p>8 caractères minimum, avec au moins une lettre et un chiffre.</p></div>
  @if ($errors->any())
    <div class="pf-avis pf-avis-erreur"><ul>@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
  @endif
  @if (session('succes'))<div class="pf-avis pf-avis-ok">{{ session('succes') }}</div>@endif
  <div class="pf-carte"><div class="pf-carte-corps">
    <form method="POST" action="{{ route('portail.nouveau.post') }}">
      @csrf
      <input type="hidden" name="jeton" value="{{ $jeton }}">
      <div class="pf-champ"><label for="email">Adresse email</label>
        <input type="email" name="email" id="email" value="{{ old('email', $email) }}" required maxlength="190" autocomplete="email"></div>
      <div class="pf-champ"><label for="password">Nouveau mot de passe</label>
        <input type="password" name="password" id="password" required autocomplete="new-password"></div>
      <div class="pf-champ"><label for="password_confirmation">Confirmer le mot de passe</label>
        <input type="password" name="password_confirmation" id="password_confirmation" required autocomplete="new-password"></div>
      <button type="submit" class="pf-bouton">Changer le mot de passe</button>
    </form>
    <p class="pf-liens"><a href="{{ route('portail.connexion') }}">Retour à la connexion</a></p>
  </div></div>
</div>
@endsection
