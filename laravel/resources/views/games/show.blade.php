@extends('layouts.app', ['title' => $game['title']])

@section('content')
    @include('partials.chart-setup')
    @include('partials.session-editor-setup')
    @include('games._panel')
@endsection
