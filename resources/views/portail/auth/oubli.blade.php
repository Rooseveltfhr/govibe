@extends('portail.layout')
@section('titre', 'Mot de passe oublié')

@section('contenu')
<div class="pf-auth">
  <div class="pf-auth-tete"><h1>Mot de passe oublié</h1><p>Nous vous envoyons un lien pour en choisir un nouveau.</p></div>
  @if ($errors->any())
    <div class="pf-avis pf-avis-erreur"><ul>@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
  @endif
  @if (session('succes'))<div class="pf-avis pf-avis-ok">{{ session('succes') }}</div>@endif
  <div class="pf-carte"><div class="pf-carte-corps">
    <form method="POST" action="{{ route('portail.oubli.post') }}">
      @csrf
      <div class="pf-champ"><label for="email">Adresse email</label>
        <input type="email" name="email" id="email" value="{{ old('email') }}" required maxlength="190" autocomplete="email" autofocus></div>
      <button type="submit" class="pf-bouton">Envoyer le lien</button>
    </form>
    <p class="pf-liens"><a href="{{ route('portail.connexion') }}">Retour à la connexion</a></p>
  </div></div>
</div>
@endsection
