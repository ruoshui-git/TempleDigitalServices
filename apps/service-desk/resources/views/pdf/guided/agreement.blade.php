@extends('pdf.layout', ['documentLocale' => $language === 'zh-CN' ? 'zh_CN' : 'en'])

@section('styles')
    h1 { font-size: 18pt; margin-block: 0 4mm; }
    p { margin-block: 2mm; }
    th { width: 34%; }
@endsection

@section('content')
@php
    $locale = $language === 'zh-CN' ? 'zh_CN' : 'en';
    $label = static fn (string $key): string => __('guided.' . $key, [], $locale);
    $answer = static fn (bool $value): string => $label($value ? 'yes' : 'no');
    $rows = [
        'name' => $values->name,
        'phone' => $values->phone,
        'email' => $values->email,
        'address' => $values->address,
        'preferred_language' => $label($values->preferred_language === 'zh-CN' ? 'chinese' : 'english'),
        'emergency_name' => $values->emergency_contact->name ?? null,
        'emergency_phone' => $values->emergency_contact->phone ?? null,
        'consent_registration' => $answer($values->consent_registration),
        'consent_contact' => $answer($values->consent_contact),
        'registration_public_id' => $registrationId,
        'submission_version' => $submissionVersion,
        'prepared_at' => $preparedAt,
    ];
@endphp
<h1>{{ $label('agreement') }}</h1>
<p>{{ $label('agreement_purpose') }}</p>
<p>{{ $label('agreement_contact') }}</p>
<table>
    <tbody>
    @foreach ($rows as $key => $value)
        <tr>
            <th scope="row">{{ $label($key) }}</th>
            <td>{{ $value ?? '—' }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
@endsection
