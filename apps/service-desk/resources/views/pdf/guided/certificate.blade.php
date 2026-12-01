@extends('pdf.layout', ['documentLocale' => $language === 'zh-CN' ? 'zh_CN' : 'en'])

@section('styles')
    h1 { font-size: 18pt; margin-block: 0 4mm; }
    th { width: 32%; }
    td, th { padding: 1.4mm 2mm; }
    .signature { display: block; max-width: 140mm; max-height: 38mm; }
    .intent { margin-block: 1mm; }
    .checksum { font-variant-ligatures: none; letter-spacing: 0.025em; }
@endsection

@section('content')
@php
    $locale = $language === 'zh-CN' ? 'zh_CN' : 'en';
    $label = static fn (string $key): string => __('guided.' . $key, [], $locale);
    $rows = [
        'schema_version' => $certificate->schema_version,
        'document_public_id' => $certificate->document_public_id,
        'sha256' => $certificate->sha256,
        'document_version' => $certificate->document_version,
        'submission_version' => $certificate->submission_version,
        'registration_public_id' => $certificate->registration_public_id,
        'signature_sha256' => $certificate->signature_sha256,
        'signed_at' => $certificate->signed_at,
        'workstation_public_id' => $certificate->workstation_public_id,
        'session_public_id' => $certificate->session_public_id,
        'generation' => $certificate->generation,
        'ua_sha256' => $certificate->ua_sha256,
    ];
@endphp
<h1>{{ $label('certificate') }}</h1>
<table>
    <tbody>
    @foreach ($rows as $key => $value)
        <tr>
            <th scope="row">{{ $label($key) }}</th>
            <td @class(['checksum' => str_ends_with($key, 'sha256')])>{{ $value }}</td>
        </tr>
    @endforeach
    <tr>
        <th scope="row">{{ $label('signature_intent') }}</th>
        <td>
            <p class="intent" lang="zh-CN">{{ $certificate->intent->zh }}</p>
            <p class="intent" lang="en">{{ $certificate->intent->en }}</p>
        </td>
    </tr>
    </tbody>
</table>
<p>{{ $label('handwritten_signature') }}</p>
<img class="signature" alt="{{ $label('handwritten_signature') }}" src="data:image/png;base64,{{ $ink }}">
@endsection
