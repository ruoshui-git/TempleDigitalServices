@extends('pdf.layout')

@section('content')
<style>
    body { margin: 0; }
    @include('batches.print-styles')
</style>
@include('batches.document')
@endsection
