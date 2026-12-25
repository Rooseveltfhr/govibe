@extends('voadix.portail.cadre')
@section('page', __('voadix.compte.nav_factures'))
@section('corps')
<h1>{{ __('voadix.compte.nav_factures') }}</h1>
@include('voadix.portail._factures')
@include('voadix.portail._pages', ['liste' => $factures])
@endsection
