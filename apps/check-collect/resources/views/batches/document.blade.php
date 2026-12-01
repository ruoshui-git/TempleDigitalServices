@php
    $batch = $manifest['batch'];
    $totals = $manifest['totals'];
@endphp
<main>
    <header>
        @if ($pdfDemo)
            <p class="sample-data"><span>{{ __('pdf.sample_data', [], 'zh_CN') }}</span> · <span lang="en">{{ __('pdf.sample_data', [], 'en') }}</span></p>
        @endif
        <h1>{{ $batch['report_heading'] }}</h1>
        <p>
            <strong>{{ $batch['title'] }}</strong>
            @if ($batch['kind'] === 'amended')
                · <strong>{{ __('batches.amended', [], 'zh_CN') }}</strong>
            @endif
            @if ($marker)
                · <strong>{{ $marker }}</strong>
            @endif
        </p>
        <p>{{ __('batches.batch_code', [], 'zh_CN') }} {{ $batch['code'] }} <span lang="en">({{ __('batches.batch_code', [], 'en') }})</span> · {{ __('batches.report_revision', ['revision' => $batch['report_revision']], 'zh_CN') }}</p>
        <p>{{ __('batches.report_range', ['location' => $batch['location']['name'], 'from' => $totals['date_from'], 'to' => $totals['date_to']], 'zh_CN') }}</p>
        @if ($batch['notes'] !== null)
            <p class="notes">{{ __('batches.notes', [], 'zh_CN') }}：{{ $batch['notes'] }}</p>
        @endif
    </header>
    <table>
        <thead>
            <tr>
                @foreach (['seq', 'member', 'payer', 'number', 'date', 'purpose', 'amount', 'notes'] as $column)
                    <th scope="col" @class(['amount' => $column === 'amount'])>{{ __('batches.' . $column, [], 'zh_CN') }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($manifest['rows'] as $row)
                <tr>
                    <td>{{ $row['seq'] }}</td>
                    <td>{{ $row['member_name'] }}</td>
                    <td>{{ $row['payer_name'] ?? $row['member_name'] }}</td>
                    <td class="check-number">{{ $row['check_number'] }}</td>
                    <td class="date">{{ $row['check_date'] }}</td>
                    <td>{{ $row['purpose_label_zh'] }}</td>
                    <td class="amount">{{ \App\CheckCollect\Reports\ReportDocument::amount($row['amount_cents']) }}</td>
                    <td class="notes">{{ $row['notes'] }}@if ($row['divergence']['amount'] || $row['divergence']['purpose'])<br>{{ __('batches.divergence', [], 'zh_CN') }}@endif</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @if ($manifest['amendments'] !== [])
        <h2>{{ __('batches.changes', [], 'zh_CN') }}</h2>
        <ul>
            @foreach ($manifest['amendments'] as $change)
                @php
                    $field = $change['field'];
                    $before = $change['before'];
                    $after = $change['after'];
                    if ($field === 'purpose') {
                        $before = $before['purpose_label_zh'];
                        $after = $after['purpose_label_zh'];
                    } elseif ($field === 'amount_cents') {
                        $before = \App\CheckCollect\Reports\ReportDocument::amount($before);
                        $after = \App\CheckCollect\Reports\ReportDocument::amount($after);
                    }
                @endphp
                <li>{{ $change['check_public_id'] }} · {{ __('batches.' . ($field === 'amount_cents' ? 'amount' : $field), [], 'zh_CN') }} · {{ $before ?? '—' }} → {{ $after ?? '—' }} · {{ $change['reason'] }}</li>
            @endforeach
        </ul>
    @endif
    <section class="totals">
        <h2>{{ __('batches.report_total', ['count' => $totals['count'], 'amount' => \App\CheckCollect\Reports\ReportDocument::amount($totals['amount_cents'])], 'zh_CN') }}</h2>
        <p>{{ __('batches.signature_line', [], 'zh_CN') }}</p>
        <p class="screen-only">{{ __('batches.checksum', [], 'zh_CN') }} {{ $checksum }}</p>
    </section>
</main>
