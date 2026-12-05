<?php

use App\Models\ExternalApp;
use App\ServiceDesk\ExternalOrigins;
use App\ServiceDesk\ExternalPresentation;
use App\Support\Tx;
use Dotenv\Dotenv;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;

return new class() extends Migration {
    public $withinTransaction = false;

    public function up(): void
    {
        try {
            // Laravel skips loading .env when configuration is cached.
            $file = app()->configurationIsCached()
                ? Dotenv::createArrayBacked(app()->environmentPath(), app()->environmentFile())->safeLoad()
                : [];
            $url = Env::get('TDS_CHMEETINGS_URL', $file['TDS_CHMEETINGS_URL'] ?? null);
            $origin = is_string($url) ? ExternalOrigins::origin($url) : null;
            $valid = ExternalOrigins::isChMeetings($origin);

            Tx::write(static function () use ($url, $origin, $valid): void {
                $legacy = DB::table('external_apps')->where('key', ExternalPresentation::RETIRED_KEY);
                $active = $legacy->value('status') === 'active';
                $legacy->update(['status' => 'blocked']);

                if (ExternalApp::query()->whereKey('chmeetings')->exists()) {
                    return;
                }
                $app = new ExternalApp();
                $app->key = 'chmeetings';
                $app->name_zh = 'ChMeetings 表单';
                $app->name_en = 'ChMeetings form';
                $app->url = $valid ? $url : null;
                $app->origin = $valid ? $origin : null;
                $app->mode = 'iframe';
                $app->status = $valid && $active ? 'active' : 'blocked';
                $app->save();
            });
        } catch (Throwable) {
            throw new RuntimeException('Could not migrate the retired external form entry.');
        }
    }

    public function down(): void
    {
        // Keep migrated links and leave the retired entry blocked.
    }
};
