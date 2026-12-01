<!doctype html>
<html lang="{{ str_replace('_', '-', ($documentLocale ?? app()->getLocale())) }}">
<head>
<meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; font-src file:; img-src data:">
<style>
    @font-face {
        font-family: "Noto Sans CJK SC";
        src: url("{{ $pdfRegularFont }}") format("opentype");
        font-weight: 400;
    }

    @font-face {
        font-family: "Noto Sans CJK SC";
        src: url("{{ $pdfBoldFont }}") format("opentype");
        font-weight: 700;
    }

    @page {
        size: A4 portrait;
        margin: 18mm;

        @bottom-center {
            content: {!! __('pdf.page_counter', [], $documentLocale ?? null) !!};
            font-family: "Noto Sans CJK SC";
            font-size: 9pt;
        }
    }

    body {
        font-family: "Noto Sans CJK SC";
        font-synthesis: none;
        font-size: 10pt;
        font-variant-numeric: tabular-nums;
    }

    table {
        width: 100%;
        border-collapse: collapse;
    }

    thead { display: table-header-group; }
    tr { break-inside: avoid; }
    th, td {
        padding: 2mm;
        border-bottom: 0.25mm solid;
        text-align: start;
        overflow-wrap: anywhere;
    }

    @yield('styles')

    .amount { text-align: end; }

    .watermark {
        position: fixed;
        inset: 42% 0 auto;
        margin: 0;
        text-align: center;
        transform: rotate(-30deg);
        opacity: 0.18;
        font-size: 32pt;
        font-weight: 700;
    }
</style>
</head>
<body>
@if ($pdfDemo)
    <p class="watermark">{{ __('pdf.demo_watermark', [], $documentLocale ?? null) }}</p>
@endif
@yield('content')
</body>
</html>
