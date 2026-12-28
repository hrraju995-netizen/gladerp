@extends('layouts.preview')
@section('title', $title)
@section('description', $description)
@section('content')
    <nav class="master-draft-tabs" aria-label="Master data workspaces">
        @foreach(['products' => 'Products', 'warehouses' => 'Warehouses', 'customers' => 'Customers', 'suppliers' => 'Suppliers'] as $key => $label)
            <a href="{{ route('preview.master.'.$key) }}" @if($kind === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    <x-preview.master-draft :kind="$kind" :heading="$title" :description="$description" :fields="$fields" :notes="$notes" />
@endsection
