@extends('voadix.portail.cadre')
@section('page', __('voadix.compte.nav_services'))
@section('corps')
<h1>{{ __('voadix.compte.nav_services') }}</h1>
@include('voadix.portail._services')
@endsection
