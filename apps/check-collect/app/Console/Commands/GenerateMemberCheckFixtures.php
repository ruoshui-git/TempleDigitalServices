<?php

namespace App\Console\Commands;

use App\CheckCollect\Fixtures\CheckPhotoFixtures;
use App\CheckCollect\Fixtures\DemoDataset;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

final class GenerateMemberCheckFixtures extends Command
{
    protected $signature = 'tds:member-check-fixtures
        {--font= : An OFL Noto Sans CJK SC font file}
        {--demo : Also generate the named DemoSeeder checks in separate folders}';

    protected $description = 'Generate deterministic fictional member check photos in the ignored Phase B evidence directory';

    public function handle(): int
    {
        $font = $this->option('font') ?? config('laravel-pdf.fonts.regular');
        if (!is_string($font) || !is_file($font) || !function_exists('imagettftext')) {
            $this->error(
                'GD with FreeType and the Noto Sans CJK SC font are required. Set TDS_FONT_REGULAR_PATH or pass --font.',
            );

            return self::FAILURE;
        }

        $directory = base_path('../../artifacts/phase-b/cc-member/fixtures');
        File::ensureDirectoryExists($directory, 0o700);
        CheckPhotoFixtures::write($directory, $font);
        $this->info('Generated front.jpg, back.jpg and front-blurred.jpg in artifacts/phase-b/cc-member/fixtures.');
        if ($this->option('demo')) {
            $dataset = new DemoDataset();
            CheckPhotoFixtures::write($directory, $font, DemoDataset::photoDetails($dataset->samples));
            $this->info('Generated the named DemoSeeder check pairs in the same fixture directory.');
        }

        return self::SUCCESS;
    }
}
