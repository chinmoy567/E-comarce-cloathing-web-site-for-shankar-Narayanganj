{{-- Used for business exceptions without a dedicated page. $message is already client-safe. --}}
@extends('errors.layout')

@section('title', 'Something went wrong')
@section('code', (string) ($status ?? 500))
@section('heading', 'Something went wrong')
@section('message', $message ?? 'An unexpected error occurred.')
