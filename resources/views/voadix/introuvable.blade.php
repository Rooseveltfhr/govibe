@extends('voadix.base')
@section('titre', __('voadix.introuvable_titre').' | VOADIX')
@section('contenu')
<section class="intro" style="min-height:55vh"><div class="large"><h1>{{ __('voadix.introuvable_titre') }}</h1><p style="margin-bottom:1.5rem">{{ __('voadix.introuvable_texte') }}</p>
<a class="bouton" href="{{ \App\Support\Marque::courante()->lien('home') }}">{{ __('voadix.accueil') }}</a></div></section>
@endsection
