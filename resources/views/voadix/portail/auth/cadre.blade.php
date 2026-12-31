@extends('voadix.base')
@section('titre', trim($__env->yieldContent('page')).' | VOADIX')
@section('contenu')
<section class="bande brume auth"><div class="large"><div class="carte">
  <h1>@yield('page')</h1>
  <p class="note">@yield('texte')</p>
  @if (session('succes'))<div class="alerte ok" role="status">{{ session('succes') }}</div>@endif
  @if ($errors->any())<div class="alerte" role="alert">@foreach (array_unique($errors->all()) as $e)<div>{{ $e }}</div>@endforeach</div>@endif
  @yield('corps')
</div></div></section>
@endsection
