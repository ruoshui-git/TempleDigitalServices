<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $filename }}</title>
    <style nonce="{{ Vite::cspNonce() }}">
        body { font-family: "Noto Sans CJK SC", system-ui, sans-serif; margin: 0 auto; max-width: 174mm; padding: 18mm; }
        @media print { body { margin: 0; padding: 0; max-width: none; } }
        @include('batches.print-styles')
    </style>
</head>
<body>
@if ($pdfDemo)
    <p class="watermark" aria-hidden="true">{{ __('pdf.demo_watermark', [], 'zh_CN') }}</p>
@endif
@include('batches.document')
</body>
</html>
