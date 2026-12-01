<?php

declare(strict_types=1);

use App\Support\PdfPageAppender;
use App\Support\PdfRenderer;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\View;

$app = $argv[1] ?? '';
$output = realpath($argv[2] ?? '');
if (!in_array($app, ['check-collect', 'service-desk'], true) || $output === false || !is_dir($output)) {
    throw new InvalidArgumentException('Provide an app name and an existing output directory.');
}

$root = dirname(__DIR__, 3);
$appDirectory = "{$root}/apps/{$app}";
require "{$appDirectory}/vendor/autoload.php";

$application = require "{$appDirectory}/bootstrap/app.php";
$application->make(Kernel::class)->bootstrap();
$application->setLocale('zh_CN');
Config::set('filesystems.disks.local.root', "{$output}/private 演示/{$app}");
View::addNamespace('smokes', __DIR__ . '/views');

$renderer = new PdfRenderer();
$rows = [];
for ($index = 1; $index <= 120; $index++) {
    $rows[] = [
        'name' => sprintf('虚构成员%03d', $index),
        'check' => sprintf('%06d', $index),
        'amount' => '123.45',
    ];
}

$report = "{$output}/{$app}.pdf";
$renderer->render('smokes::report', ['rows' => $rows], $report);

if ($app === 'service-desk') {
    $certificate = "{$output}/certificate.pdf";
    $renderer->render('smokes::certificate', ['reviewedHash' => hash_file('sha256', $report)], $certificate);
    (new PdfPageAppender())->append($report, $certificate, "{$output}/signed-derivative.pdf");

    Config::set('laravel-pdf.demo', false);
    $application->setLocale('en');
    $renderer->render('smokes::certificate', ['reviewedHash' => hash_file('sha256', $report)], "{$output}/no-watermark.pdf");
}
