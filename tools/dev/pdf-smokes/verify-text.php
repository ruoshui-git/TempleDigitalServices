<?php

declare(strict_types=1);

use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfHexString;
use setasign\Fpdi\PdfParser\Type\PdfStream;
use setasign\Fpdi\PdfParser\Type\PdfString;
use setasign\Fpdi\PdfParser\Type\PdfToken;
use setasign\Fpdi\PdfParser\Type\PdfType;
use setasign\Fpdi\PdfReader\PdfReader;

require dirname(__DIR__, levels: 3) . '/apps/service-desk/vendor/autoload.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** Read the fixed-width ToUnicode maps emitted by Chrome for the smoke fixture. */
function font_mapping(string $cmap): array
{
    check(
        preg_match('/begincodespacerange\s+<0+>\s+<(F+)>/i', $cmap, $width) === 1,
        message: 'Missing glyph code width.',
    );
    $digits = strlen($width[1]);
    preg_match_all('/beginbfchar(.*?)endbfchar/s', $cmap, $blocks);
    $map = [];
    foreach ($blocks[1] as $block) {
        preg_match_all('/<([0-9A-F]+)>\s+<([0-9A-F]+)>/i', $block, $chars, PREG_SET_ORDER);
        foreach ($chars as [, $code, $unicode]) {
            $map[strtoupper($code)] = mb_convert_encoding(
                hex2bin($unicode),
                to_encoding: 'UTF-8',
                from_encoding: 'UTF-16BE',
            );
        }
    }
    preg_match_all('/beginbfrange(.*?)endbfrange/s', $cmap, $blocks);
    foreach ($blocks[1] as $block) {
        preg_match_all(
            '/<([0-9A-F]+)>\s+<([0-9A-F]+)>\s+(?:<([0-9A-F]+)>|\[([^\]]*)\])/i',
            $block,
            $ranges,
            PREG_SET_ORDER,
        );
        foreach ($ranges as $range) {
            [, $from, $to, $base] = $range;
            if ($base === '') {
                preg_match_all('/<([0-9A-F]+)>/i', $range[4], $characters);
            }
            for ($code = hexdec($from); $code <= hexdec($to); $code++) {
                $offset = $code - hexdec($from);
                $unicode = $base === ''
                    ? $characters[1][$offset]
                    : sprintf('%0' . strlen($base) . 'X', hexdec($base) + $offset);
                $map[sprintf('%0' . $digits . 'X', $code)] = mb_convert_encoding(
                    hex2bin($unicode),
                    to_encoding: 'UTF-8',
                    from_encoding: 'UTF-16BE',
                );
            }
        }
    }
    return [$digits, $map];
}

function decode_text(PdfType $value, int $digits, array $mapping): string
{
    $text = '';
    foreach ($value instanceof PdfArray ? $value->value : [$value] as $fragment) {
        $hex = match (true) {
            $fragment instanceof PdfHexString => $fragment->value,
            $fragment instanceof PdfString => bin2hex(PdfString::unescape($fragment->value)),
            default => '',
        };
        foreach (str_split(strtoupper($hex), $digits) as $glyph) {
            $text .= $mapping[$glyph] ?? throw new RuntimeException("Unmapped PDF glyph {$glyph}.");
        }
    }
    return $text;
}

function extract_page_text(PdfParser $document, PdfType $resources, string $content, int $depth = 0): string
{
    check($depth < 8, message: 'Unexpected nesting of PDF forms.');
    $resources = PdfDictionary::ensure(PdfType::resolve($resources, $document));
    $resource = static function (string $kind, string $name) use ($resources, $document): PdfType {
        $dictionary = PdfType::resolve(PdfDictionary::get($resources, $kind), $document);
        return PdfType::resolve(PdfDictionary::get($dictionary, $name), $document);
    };
    $stream = new PdfParser(StreamReader::createByString($content));
    $fonts = [];
    $font = '';
    $operands = [];
    $text = '';
    while (($token = $stream->readValue()) !== false) {
        if (!$token instanceof PdfToken) {
            $operands[] = $token;
            continue;
        }
        if ($token->value === 'Tf') {
            $font = $operands[0]->value;
            if (!array_key_exists($font, $fonts)) {
                $dictionary = $resource('Font', $font);
                $unicode = PdfStream::ensure(PdfType::resolve(PdfDictionary::get($dictionary, 'ToUnicode'), $document));
                $fonts[$font] = font_mapping($unicode->getUnfilteredStream());
            }
        }
        if (in_array($token->value, ['Tj', 'TJ', "'", '"'], strict: true)) {
            [$digits, $mapping] = $fonts[$font];
            $text .= decode_text(end($operands), $digits, $mapping);
        }
        if ($token->value === 'Do') {
            $form = PdfStream::ensure($resource('XObject', $operands[0]->value));
            if (PdfDictionary::get($form->value, 'Subtype')->value === 'Form') {
                $text .= extract_page_text(
                    $document,
                    PdfDictionary::get($form->value, 'Resources'),
                    $form->getUnfilteredStream(),
                    $depth + 1,
                );
            }
        }
        $operands = [];
    }
    return $text;
}

function pages(string $file): array
{
    $parser = new PdfParser(StreamReader::createByFile($file));
    $reader = new PdfReader($parser);
    $pages = [];
    for ($number = 1; $number <= $reader->getPageCount(); $number++) {
        $page = $reader->getPage($number);
        $pages[] = extract_page_text($parser, $page->getAttribute('Resources'), $page->getContentStream());
    }
    return $pages;
}

$output = $argv[1];
foreach (['check-collect', 'service-desk'] as $app) {
    $report = pages("{$output}/{$app}.pdf");
    check(count($report) > 1, "{$app} report should span multiple pages.");
    foreach ($report as $index => $page) {
        // Chrome's ToUnicode maps may use CJK compatibility radicals for these glyphs.
        $page = strtr(Normalizer::normalize($page, Normalizer::FORM_KC), ['⻚' => '页']);
        $counter = sprintf('第 %d 页 / 共 %d 页', $index + 1, count($report));
        check(str_contains($page, $counter), "Missing page counter: {$counter}");
        foreach (['姓名', '支票号码', '金额', '演示数据', 'SAMPLE'] as $label) {
            check(str_contains($page, $label), "Missing report heading or watermark: {$label}");
        }
    }
    preg_match_all('/虚构成员\d{9}123\.45/u', Normalizer::normalize(implode($report), Normalizer::FORM_KC), $members);
    check(
        $members[0] === array_map(
            static fn(int $row): string => sprintf('虚构成员%03d%06d123.45', $row, $row),
            range(1, end: 120),
        ),
        "{$app} report does not contain the 120 expected rows in order.",
    );
    printf("%s: %d pages, 120 Chinese rows.\n", $app, count($report));
}
$certificate = pages("{$output}/certificate.pdf");
$signed = pages("{$output}/signed-derivative.pdf");
check(
    count($certificate) === 1 && $signed === [...$report, ...$certificate],
    message: 'FPDI page count or text differs.',
);
check(
    str_contains($signed[array_key_last($signed)], hash_file('sha256', "{$output}/service-desk.pdf")),
    message: 'The appended certificate does not identify the original report.',
);
echo "FPDI derivative: exact extracted text on every page, including the appended certificate.\n";
