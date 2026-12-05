@extends('layouts.app-shell')

@section('title', __('batch_log.index.title').' · '.config('app.name'))
@section('page_heading', __('batch_log.index.title'))

@section('content')
    <livewire:dashboard.production-batches-index />
@endsection
