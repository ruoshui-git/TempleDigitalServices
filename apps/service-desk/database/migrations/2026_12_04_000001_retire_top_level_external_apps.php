<?php

use App\Support\Tx;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class() extends Migration {
    public $withinTransaction = false;

    public function up(): void
    {
        Tx::write(static function (): void {
            DB::table('external_apps')->where('mode', 'top_level')->update(['mode' => 'iframe', 'status' => 'blocked']);
        });
    }

    public function down(): void
    {
        // Converted rows remain blocked until an administrator explicitly reactivates them.
    }
};
