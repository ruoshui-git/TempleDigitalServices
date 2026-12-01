<?php

namespace Database\Seeders;

use App\CheckCollect\Data\CheckFormat;
use App\CheckCollect\Fixtures\DemoDataset;
use App\CheckCollect\Fixtures\DemoSignature;
use App\CheckCollect\Services\Catalog;
use App\CheckCollect\Services\CheckCorrections;
use App\CheckCollect\Services\CheckTransitions;
use App\CheckCollect\Services\MemberWorkflow;
use App\CheckCollect\Services\QuickEntry;
use App\Enums\GrantKind;
use App\Enums\PhotoSide;
use App\Models\Check;
use App\Models\Location;
use App\Models\User;
use App\Support\Locale;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use SensitiveParameter;

// The member and staff examples share the receipt, verification and evidence workflows.
// @mago-expect lint:too-many-methods
final readonly class DemoChecks
{
    private const Locale LOCALE = Locale::Chinese;
    private const string WRONG_AMOUNT = '演示 · 登记金额与纸质支票不一致';
    private const string REPLACE = '演示 · 原支票需更换';

    /** @param array<string, string> $purposes */
    public function __construct(
        private DemoDataset $dataset,
        private Location $location,
        private User $collector,
        private array $purposes,
        private string $photoDirectory,
    ) {}

    public function seedExamples(User $admin): void
    {
        foreach ($this->dataset->liveSamples as $key) {
            $this->member($key);
        }

        $this->seedCorrections();
        $this->seedPhotoExamples($admin);
        $this->seedReplacements();

        $this->staff('quick_entry', accept: true);
        $this->staff('custom_purpose', accept: true);
        $this->transition($this->staff('returned'), 'return', '演示 · 已把支票退回信众');
        $this->transition($this->staff('replacement_pending'), 'require_replacement', self::REPLACE);

        $this->staff('duplicate_original', accept: true);
        $this->staff('duplicate_candidate');
    }

    public function bulk(int $number): Check
    {
        $key = 'bulk-' . $number;
        $sample = $this->dataset->bulk($number);

        return $number <= 60
            ? $this->accept($this->receive($this->member($key, $sample)))
            : $this->staff($key, $sample, accept: true);
    }

    private function seedCorrections(): void
    {
        $changes = new CheckCorrections();
        $this->stageAmount($this->receive($this->member('amount_pending')), 'amount_pending');
        $this->stageAmount($this->staff('amount_staff_pending'), 'amount_staff_pending');

        $key = 'amount_member_corrected';
        $check = $this->wrongAmount($this->receive($this->member($key)));
        $workflow = new MemberWorkflow();
        $link = $workflow->issue(
            $this->collector,
            $check->public_id,
            $check->revision,
            GrantKind::Correction,
            self::WRONG_AMOUNT,
        );
        $token = $workflow->redeem(Str::afterLast($link['url'], '/'))->token();
        $draft = $workflow->edit($token, $check->public_id, self::LOCALE, $link['revision'], [
            'amount' => $this->physicalAmount($key),
        ]);
        $this->accept($this->sign($key, $token, $draft));

        $key = 'amount_staff_corrected';
        $staged = $this->stageAmount($this->staff($key), $key);
        $this->accept($changes->promote($this->collector, $staged->public_id, $staged->revision, ['intent' => true]));
    }

    private function seedPhotoExamples(User $admin): void
    {
        // Represent a registration made before the location required both sides.
        $catalog = new Catalog();
        $location = ['name' => $this->location->name, 'active' => true];
        $catalog->location(
            $admin,
            [...$location, 'required' => ['front' => true, 'back' => false]],
            $this->location->public_id,
        );
        try {
            $check = $this->receive($this->member('missing_back', onlyFront: true));
            $this->transition($check, 'hold', '演示 · 缺少背面照片');
        } finally {
            $catalog->location(
                $admin,
                [...$location, 'required' => ['front' => true, 'back' => true]],
                $this->location->public_id,
            );
        }

        $check = $this->receive($this->member('unclear_front'));
        $note = '演示 · 正面照片模糊，无法核对支票';
        $check = new CheckTransitions()->verify($this->collector, $check->public_id, $check->revision, [
            'verification' => 'discrepancy',
            'note' => $note,
        ]);
        $this->transition($check, 'hold', $note);
    }

    private function seedReplacements(): void
    {
        $predecessor = $this->transition($this->staff('returned_predecessor'), 'require_replacement', self::REPLACE);
        $successor = $this->staff('returned_successor', predecessor: $predecessor);
        $this->transition($predecessor, 'return', '演示 · 原支票已退回，现场收取新支票');
        $this->accept($successor);

        $predecessor = $this->transition($this->member('cancelled_predecessor'), 'require_replacement', self::REPLACE);
        $workflow = new MemberWorkflow();
        $link = $workflow->issue(
            $this->collector,
            $predecessor->public_id,
            $predecessor->revision,
            GrantKind::Replacement,
            self::REPLACE,
        );
        $this->transition($predecessor->refresh(), 'cancel', '演示 · 未收到原纸质支票，取消原登记');
        $token = $workflow->redeem(Str::afterLast($link['url'], '/'))->token();
        $start = $workflow->startReplacement($token, $predecessor->public_id, self::LOCALE);
        $successor = $this->member('cancelled_successor', start: $start);
        $this->accept($this->receive($successor));
    }

    /**
     * @param array<string, mixed>|null $sample
     * @param array{draft: array<string, mixed>, credential: \App\CheckCollect\Data\Credential}|null $start
     */
    private function member(string $key, ?array $sample = null, bool $onlyFront = false, ?array $start = null): Check
    {
        $sample ??= $this->dataset->samples[$key];
        $workflow = new MemberWorkflow();
        $start ??= $workflow->start($this->location->slug, self::LOCALE);
        $token = $start['credential']->token();
        $id = $start['draft']['public_id'];
        $draft = $workflow->edit($token, $id, self::LOCALE, $start['draft']['revision'], [
            ...self::values($sample),
            'purpose_category_id' => $this->purposes[$sample['purpose']],
        ]);
        foreach ($this->photos($key, $onlyFront) as $side => $bytes) {
            $upload = $workflow->photo($token, $id, self::LOCALE, $draft['revision'], PhotoSide::from($side), $bytes);
            $draft['revision'] = $upload['revision'];
        }

        return $this->sign($key, $token, $draft);
    }

    /** @param array<string, mixed> $draft */
    private function sign(string $key, #[SensitiveParameter] string $token, array $draft): Check
    {
        $workflow = new MemberWorkflow();
        $id = $draft['public_id'];
        $revision = $draft['revision'];
        $review = $workflow->review($token, $id, self::LOCALE, $revision);
        $version = $draft['check_version'];
        $workflow->submit($token, $id, self::LOCALE, 'demo-member-' . $key . '-' . $version, [
            'expected_revision' => $revision,
            'review_digest' => $review['review_digest'],
            'signature_png' => base64_encode(DemoSignature::png($key, $version)),
            'intent' => true,
        ]);

        return Check::query()->where('public_id', $id)->sole();
    }

    /** @param array<string, mixed>|null $sample */
    private function staff(string $key, ?array $sample = null, bool $accept = false, ?Check $predecessor = null): Check
    {
        $sample ??= $this->dataset->samples[$key];
        $purpose = $sample['purpose'] === 'custom'
            ? ['kind' => 'custom', 'label' => $this->dataset->customPurpose]
            : ['kind' => 'category', 'purpose_category_id' => $this->purposes[$sample['purpose']]];

        return new QuickEntry()->quickEntry(
            $this->collector,
            [
                'location_public_id' => $this->location->public_id,
                'values' => [...self::values($sample), 'purpose' => $purpose, 'staff_notes' => null],
                'custody' => 'received',
                'verification' => ['verification' => $accept ? 'verified' : 'unverified', 'note' => null],
                'accept' => $accept,
                'replaces_check_id' => $predecessor?->public_id,
                'override' => null,
                'attestation' => ['intent' => true],
            ],
            $this->photos($key),
        );
    }

    private function stageAmount(Check $received, string $key): Check
    {
        $check = $this->wrongAmount($received);

        return new CheckCorrections()->stage($this->collector, $check->public_id, $check->revision, [
            'amount' => $this->physicalAmount($key),
        ]);
    }

    private function wrongAmount(Check $check): Check
    {
        $transitions = new CheckTransitions();
        $check = $transitions->verify($this->collector, $check->public_id, $check->revision, [
            'verification' => 'discrepancy',
            'note' => self::WRONG_AMOUNT,
        ]);

        return $transitions->transition($this->collector, $check->public_id, $check->revision, [
            'action' => 'require_correction',
            'reason' => self::WRONG_AMOUNT,
            'fields' => ['amount'],
        ]);
    }

    private function transition(Check $check, string $action, string $reason): Check
    {
        return new CheckTransitions()->transition($this->collector, $check->public_id, $check->revision, [
            'action' => $action,
            'reason' => $reason,
        ]);
    }

    private function receive(Check $check): Check
    {
        return new CheckTransitions()->receive($this->collector, $check->public_id, $check->revision);
    }

    private function accept(Check $check): Check
    {
        $transitions = new CheckTransitions();
        $verified = $transitions->verify($this->collector, $check->public_id, $check->revision, [
            'verification' => 'verified',
            'note' => null,
        ]);

        return $transitions->transition($this->collector, $verified->public_id, $verified->revision, [
            'action' => 'accept',
        ]);
    }

    private function physicalAmount(string $key): string
    {
        return CheckFormat::decimal($this->dataset->samples[$key]['amount_cents']);
    }

    /** @param array<string, mixed> $sample
     * @return array<string, ?string>
     */
    private static function values(array $sample): array
    {
        return [
            'member_name' => $sample['member_name'],
            'payer_name' => $sample['payer_name'],
            'contact' => null,
            'check_number' => $sample['check_number'],
            'check_date' => $sample['check_date'],
            'amount' => CheckFormat::decimal($sample['entered_amount_cents'] ?? $sample['amount_cents']),
            'notes' => null,
        ];
    }

    /** @return array<string, string> */
    private function photos(string $key, bool $onlyFront = false): array
    {
        $path = $this->photoDirectory . '/' . $key;
        $front = File::get($path . '/front.jpg');

        return $onlyFront ? ['front' => $front] : ['front' => $front, 'back' => File::get($path . '/back.jpg')];
    }
}
