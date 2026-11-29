@extends('layouts.admin')

@section('title', $product->name.' images')

@section('content')
    <h1 class="text-2xl font-bold text-text-primary">{{ $product->name }}</h1>
    <p class="mt-xs text-sm text-text-secondary">Product images</p>

    <div class="mt-lg">
        <x-admin.image-manager :product="$product" :images="$images" :max-images="$maxImages" />
    </div>
@endsection
