@extends('pdf.layout')

@section('content')
<h1>签名证书</h1>
<p>演示协议版本 1</p>
<p>SHA-256 {{ $reviewedHash }}</p>
@endsection
