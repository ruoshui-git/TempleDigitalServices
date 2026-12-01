<?php

namespace App\CheckCollect\Fixtures;

use App\CheckCollect\Data\CheckFormat;
use Illuminate\Support\Facades\File;

/**
 * @phpstan-type Sample array{member_name: string, payer_name: ?string, check_number: string, check_date: string, amount_cents: int, purpose: string, entered_amount_cents?: int, unclear_front?: bool}
 * @phpstan-type BatchSpec array{title: string, report_heading: string, code: string, first: int, last: int, status: string, count: int, total_cents: int, effective_revision: ?int}
 */
final readonly class DemoDataset
{
    public const string FIRST_DAY = '2026-06-18';
    public const string SECOND_DAY = '2026-06-19';
    public const string HANDOVER_DAY = '2026-06-20';
    public const int BULK_ROWS = 81;

    public string $customPurpose;
    /** @var list<string> */
    public array $liveSamples;
    /** @var array<string, array{name_zh: string, name_en: string}> */
    public array $categories;
    /** @var array<string, Sample> */
    public array $samples;
    /** @var array<string, BatchSpec> */
    public array $batches;

    public function __construct()
    {
        $data = json_decode(File::get(__DIR__ . '/demo.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->customPurpose = $data['custom_purpose'];
        $this->liveSamples = $data['live_samples'];
        $this->categories = $data['categories'];
        $this->samples = $data['samples'];
        $this->batches = $data['batches'];
    }

    /** @return Sample */
    public function bulk(int $number): array
    {
        $purpose = match (true) {
            $number <= $this->batches['baseline']['last'] => 'festival',
            $number >= $this->batches['multi_day_prepared']['first']
                && $number <= $this->batches['multi_day_prepared']['last']
                => 'lamp',
            default => 'general',
        };

        return [
            'member_name' => sprintf('演示信众 %03d', $number),
            'payer_name' => sprintf('演示付款人 %03d', $number),
            'check_number' => sprintf('%06d', 710_100 + $number),
            'check_date' => $purpose === 'lamp' ? '2026-06-' . (17 + ($number % 3)) : self::FIRST_DAY,
            'amount_cents' => 10_000 + (125 * $number),
            'purpose' => $purpose,
        ];
    }

    /** @return array<string, Sample> */
    public function all(): array
    {
        $checks = $this->samples;
        for ($number = 1; $number <= self::BULK_ROWS; $number++) {
            $checks['bulk-' . $number] = $this->bulk($number);
        }

        return $checks;
    }

    /**
     * @param array<string, Sample> $samples
     * @return array<string, array{payer: string, number: string, date: string, amount: string, unclear?: bool}>
     */
    public static function photoDetails(array $samples): array
    {
        return array_map(static fn(array $sample): array => [
            'payer' => $sample['payer_name'] ?? $sample['member_name'],
            'number' => $sample['check_number'],
            'date' => $sample['check_date'],
            'amount' => CheckFormat::decimal($sample['amount_cents']),
            'unclear' => $sample['unclear_front'] ?? false,
        ], $samples);
    }
}
