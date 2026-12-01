<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Inertia\View\Components\Head;
use Symfony\Component\Finder\Finder;

$app = $argv[1] ?? '';
if (!in_array($app, ['service-desk', 'check-collect'], true)) {
    throw new InvalidArgumentException('Provide the demo app name.');
}

$source = dirname(__DIR__, 3) . "/apps/{$app}";
require "{$source}/vendor/autoload.php";
$application = require "{$source}/bootstrap/app.php";
$application->make(Kernel::class)->bootstrap();

// The staff shell uses an inline Blade component. Materialize its template so
// the finder includes it alongside the ordinary views before any requests.
new Head()->resolveView();

$finder = $application['view']->getFinder();
$compiler = $application['blade.compiler'];
$viewGroups = ['' => $finder->getPaths()] + $finder->getHints();
$compiled = [];

foreach ($viewGroups as $namespace => $directories) {
    $directories = array_filter($directories, is_dir(...));
    if ($directories === []) {
        continue;
    }

    $prefix = $namespace === '' ? '' : "{$namespace}::";
    foreach (Finder::create()->files()->in($directories)->exclude('vendor')->name('*.blade.php') as $file) {
        // Artisan view:cache hashes realpath() strings. On Windows the HTTP view
        // finder joins path segments with slashes, producing different cache keys.
        $relative = substr($file->getRelativePathname(), 0, -strlen('.blade.php'));
        $path = $finder->find($prefix . str_replace(['\\', '/'], '.', $relative));
        if ($compiled[$path] ?? false) {
            continue;
        }

        $compiler->compile($path);
        if ($compiler->isExpired($path)) {
            // Blade advances an existing cache file's timestamp when it ties the source.
            $compiler->compile($path);
        }
        $compiled[$path] = true;
    }
}

printf("%s cached %d Blade views.\n", $app, count($compiled));
