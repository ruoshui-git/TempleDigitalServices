@page {
    size: A4 portrait;
    margin: 18mm;
    @bottom-center {
        content: "第 " counter(page) " 页 / 共 " counter(pages) " 页\A 生成时间 (UTC) {{ $manifest['batch']['generated_at'] }} · 清单校验码 {{ $checksum }}";
        font-family: "Noto Sans CJK SC", sans-serif;
        font-size: 7pt;
        white-space: pre;
    }
}
body { font-size: 10pt; font-variant-numeric: tabular-nums; }
h1 { font-size: 18pt; margin: 0 0 3mm; overflow-wrap: anywhere; }
h2 { font-size: 12pt; margin: 4mm 0 2mm; }
p { margin: 2mm 0; overflow-wrap: anywhere; }
table { width: 100%; border-collapse: collapse; }
thead { display: table-header-group; }
tr, .totals { break-inside: avoid; }
th, td {
    padding: 1.5mm;
    border-bottom: 0.2mm solid;
    text-align: start;
    overflow-wrap: anywhere;
}
.amount { text-align: end; white-space: nowrap; }
.date, .check-number { white-space: nowrap; }
.notes { white-space: pre-wrap; }
.totals { margin-top: 5mm; }
.sample-data {
    color: #1c1a17;
    background: #fff;
    font-weight: 700;
}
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
@media print { .screen-only { display: none; } }
