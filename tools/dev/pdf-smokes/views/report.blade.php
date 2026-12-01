@extends('pdf.layout')

@section('content')
<h1>端午节敬仪专用收费表</h1>
<table>
    <thead>
        <tr><th scope="col">姓名</th><th scope="col">支票号码</th><th scope="col" class="amount">金额</th></tr>
    </thead>
    <tbody>
    @foreach ($rows as $row)
        <tr><td>{{ $row['name'] }}</td><td>{{ $row['check'] }}</td><td class="amount">{{ $row['amount'] }}</td></tr>
    @endforeach
    </tbody>
</table>
@endsection
