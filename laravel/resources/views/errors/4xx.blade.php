{{-- Client errors without a view of their own, such as the 400 from an incomplete /connect link. --}}
@extends('errors::minimal')

@section('title', __('Error'))
@section('code', $exception->getStatusCode())
@section('message', __($exception->getMessage() ?: 'Something is wrong with this request.'))
