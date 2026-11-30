@extends('layouts.admin')

@section('title', 'Reports')

@section('content')
    @include('admin.reports.partials.tabs')

    <p class="mt-2xl rounded border border-border bg-white p-lg text-text-secondary">Nothing was loaded because the date range above is not valid. Choose a range and press Apply.</p>
@endsection
