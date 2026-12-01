<?php

namespace Database\Seeders;

use App\Models\ExternalApp;
use App\Models\ManualAsset;
use App\Models\Workstation;
use App\ServiceDesk\DeskState;
use App\ServiceDesk\ExternalPresentation;
use App\Support\Tx;
use FPDF;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class ServiceDeskDemo
{
    private const string STATION = '01K00DE0000000000000000001';
    private const string DOCUMENT = '01K00DE0000000000000000002';

    public static function seed(): void
    {
        $asset = ManualAsset::query()->where('public_id', self::DOCUMENT)->first();
        $disk = Storage::disk('local');
        $path = $asset?->path;
        $sha = $asset?->sha256;
        if ($asset === null || $path === null || !$disk->exists($path)) {
            $pdf = new FPDF();
            $pdf->AddPage();
            $pdf->SetFont('Helvetica', 'B', 20);
            $pdf->Cell(0, 16, 'SAMPLE - Visitor information', ln: 1);
            $pdf->SetFont('Helvetica', '', 13);
            $pdf->MultiCell(0, 9, 'Please ask the service desk employee if you need assistance.');
            $bytes = $pdf->Output('S');
            $sha = hash('sha256', $bytes);
            $path = 'demo/manual/' . $sha . '.pdf';
            if (!$disk->put($path, $bytes)) {
                throw new RuntimeException('Could not store the fictional visitor document.');
            }
        }

        Tx::write(static function () use ($path, $sha): void {
            if (!Workstation::query()->where('public_id', self::STATION)->exists()) {
                $station = new Workstation();
                $station->public_id = self::STATION;
                $station->name = __('desk.demo_workstation');
                $station->generation_changed_at = DeskState::now();
                $station->save();
            }
            $asset = ManualAsset::query()->where('public_id', self::DOCUMENT)->first() ?? new ManualAsset();
            $asset->public_id = self::DOCUMENT;
            $asset->path = $path;
            $asset->sha256 = $sha;
            $asset->mime = 'application/pdf';
            $asset->pages = 1;
            $asset->save();
            self::externalApps();
        });
    }

    private static function externalApps(): void
    {
        $apps = [
            ExternalPresentation::MOCK_KEY => ['外部表单演示', 'Mock external form', 'active'],
            ExternalPresentation::LIVE_KEY => ['ChMeetings 表单', 'ChMeetings form', 'blocked'],
        ];
        foreach ($apps as $key => [$zh, $en, $status]) {
            if (ExternalApp::query()->whereKey($key)->exists()) {
                continue;
            }

            // The mock follows the isolated demo listener, including alternate runtime ports.
            $app = new ExternalApp();
            $app->key = $key;
            $app->name_zh = $zh;
            $app->name_en = $en;
            $app->mode = 'iframe';
            $app->status = $status;
            $app->save();
        }
    }
}
