<?php

namespace Database\Seeders;

use App\Models\ExternalApp;
use App\Models\ManualAsset;
use App\Models\User;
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
    private const string IMAGE = '01K00DE0000000000000000003';

    public static function seed(User $employee): void
    {
        self::asset(self::DOCUMENT, 'pdf', 'application/pdf', 1, self::instructions(...));
        self::asset(self::IMAGE, 'png', 'image/png', null, static fn(): string => ServiceDeskDemoFiles::card(
            'SAMPLE - Ask at the service desk',
        ));

        $station = Tx::write(static function (): Workstation {
            $station = Workstation::query()->where('public_id', self::STATION)->first();
            if ($station === null) {
                $station = new Workstation();
                $station->public_id = self::STATION;
                $station->name = __('desk.demo_workstation');
                $station->generation_changed_at = DeskState::now();
                $station->save();
                $station->refresh();
            }
            self::externalApps();

            return $station;
        });

        ServiceDeskDemoHistory::seed($employee, $station);
    }

    /** @param \Closure(): string $generate */
    private static function asset(string $id, string $extension, string $mime, ?int $pages, \Closure $generate): void
    {
        $asset = ManualAsset::query()->where('public_id', $id)->first();
        $disk = Storage::disk('local');
        if ($asset !== null && $disk->exists($asset->path)) {
            return;
        }

        $bytes = $generate();
        $sha = hash('sha256', $bytes);
        $path = 'demo/manual/' . $sha . '.' . $extension;
        Tx::write(static function () use ($id, $path, $sha, $mime, $pages, $bytes, $disk): void {
            $asset = ManualAsset::query()->where('public_id', $id)->first() ?? new ManualAsset();
            if ($asset->exists && $disk->exists($asset->path)) {
                return;
            }
            if (!$disk->put($path, $bytes)) {
                throw new RuntimeException('Could not store a fictional visitor asset.');
            }
            $asset->public_id = $id;
            $asset->path = $path;
            $asset->sha256 = $sha;
            $asset->mime = $mime;
            $asset->pages = $pages;
            $asset->save();
        });
    }

    private static function instructions(): string
    {
        $pdf = new FPDF();
        $pdf->SetTitle('SAMPLE - Visitor information');
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', 'B', 20);
        $pdf->Cell(0, 16, 'SAMPLE - Visitor information', ln: 1);
        $pdf->SetFont('Helvetica', '', 13);
        $pdf->MultiCell(0, 9, 'Please ask the service desk employee if you need assistance.');

        return $pdf->Output('S');
    }

    private static function externalApps(): void
    {
        $apps = [
            ExternalPresentation::MOCK_KEY => ['外部表单演示', 'Mock external form', true],
            ExternalPresentation::LIVE_KEY => [
                'ChMeetings 表单',
                'ChMeetings form',
                ExternalPresentation::liveConfigured(),
            ],
        ];
        foreach ($apps as $key => [$zh, $en, $enabled]) {
            if (ExternalApp::query()->whereKey($key)->exists()) {
                continue;
            }

            // The mock follows the demo listener and the view-only URL stays in local configuration.
            $app = new ExternalApp();
            $app->key = $key;
            $app->name_zh = $zh;
            $app->name_en = $en;
            $app->mode = 'iframe';
            $app->status = $enabled ? 'active' : 'blocked';
            $app->save();
        }
    }
}
