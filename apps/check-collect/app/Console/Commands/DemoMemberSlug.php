<?php

namespace App\Console\Commands;

use App\Models\Location;
use Database\Seeders\DemoSeeder;
use Illuminate\Console\Command;

final class DemoMemberSlug extends Command
{
    protected $signature = 'tds:demo-member-slug {--allow-missing : Succeed silently without an active location}';

    protected $description = 'Print the active collection location slug for the demo launcher';

    public function handle(): int
    {
        $slug = Location::query()
            ->where('active', true)
            ->orderByRaw('slug = ? DESC', [DemoSeeder::MEMBER_SLUG])
            ->orderBy('slug')
            ->value('slug');
        if ($slug !== null) {
            $this->line($slug);

            return self::SUCCESS;
        }
        if ($this->option('allow-missing')) {
            return self::SUCCESS;
        }

        $this->output->getErrorStyle()->error('No active collection location. Run DemoSeeder to provision one.');

        return self::FAILURE;
    }
}
