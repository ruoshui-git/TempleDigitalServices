<?php

namespace App\ServiceDesk;

use App\Models\ExternalApp;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\Tx;
use stdClass;

// @mago-expect lint:cyclomatic-complexity
final class ExternalSettings
{
    private const array FIELDS = ['names', 'mode', 'status', 'note', 'url', 'origin'];

    /** @return list<array<string, mixed>> */
    public static function list(bool $admin): array
    {
        return ExternalApp::query()
            ->orderBy('key')
            ->get()
            ->map(static function (ExternalApp $app) use ($admin): array {
                $dto = [
                    'key' => $app->key,
                    'names' => ['zh' => $app->name_zh, 'en' => $app->name_en],
                    'mode' => $app->mode,
                    'status' => $app->key === ExternalPresentation::LIVE_KEY && !ExternalPresentation::liveAvailable()
                        ? 'blocked'
                        : $app->status,
                    'note' => $app->note,
                    'view_only' => $app->key === ExternalPresentation::LIVE_KEY,
                ];
                if ($admin) {
                    $dto['url'] = $app->url;
                    $dto['origin'] = $app->origin;
                }

                return $dto;
            })
            ->all();
    }

    public static function create(User $actor, stdClass $input): void
    {
        DeskInput::object($input, ['key', ...self::FIELDS]);
        $key = DeskInput::text($input->key, 'key', 40);
        if (!self::validKey($key) || $key === ExternalPresentation::LIVE_KEY) {
            DeskInput::invalid('key');
        }
        $changes = (array) $input;
        unset($changes['key']);

        Tx::write(static function () use ($actor, $changes, $key): void {
            if (ExternalApp::query()->whereKey($key)->exists()) {
                DeskInput::invalid('key');
            }
            $app = new ExternalApp();
            $app->key = $key;
            self::save($app, $changes);
            self::audit($actor, $app, 'external_app.create');
        });
    }

    public static function edit(User $actor, string $key, stdClass $input): void
    {
        if (!self::validKey($key)) {
            throw new DeskError('E-SCOPE');
        }
        $changes = (array) $input;
        if (array_diff(array_keys($changes), self::FIELDS) !== []) {
            DeskInput::invalid('body');
        }

        Tx::write(static function () use ($actor, $changes, $key): void {
            $app = ExternalApp::query()->find($key) ?? throw new DeskError('E-SCOPE');
            self::save($app, $changes);
            self::audit($actor, $app, 'external_app.update');
        });
    }

    private static function audit(User $actor, ExternalApp $app, string $action): void
    {
        AuditLogger::record([
            'actor_type' => 'staff',
            'actor_id' => strtoupper($actor->public_id),
            'subject_type' => 'external_app',
            'subject_public_id' => $app->public_id,
            'action' => $action,
        ]);
    }

    private static function validKey(string $key): bool
    {
        return preg_match('/\A[a-z][a-z0-9-]{0,39}\z/', $key) === 1;
    }

    /** @param array<string, mixed> $changes */
    private static function save(ExternalApp $app, array $changes): void
    {
        foreach ($changes as $field => $value) {
            match ($field) {
                'names' => self::names($app, $value),
                'note' => $app->note = DeskInput::nullableText($value, $field, 500),
                'mode' => $app->mode = self::option($value, $field, ['iframe', 'top_level']),
                'status' => $app->status = self::option($value, $field, ['active', 'blocked']),
                'origin', 'url' => self::address($app, $field, $value),
                default => DeskInput::invalid('body'),
            };
        }

        $copy = implode("\n", [$app->name_zh, $app->name_en, $app->note ?? '']);
        if (
            preg_match('~(?:https?://)?(?:[a-z0-9-]+\.)+chmeetings\.com\.?(?::[0-9]+)?/(?:[^/\s]+/)?forms/~i', $copy)
            === 1
        ) {
            throw new DeskError('E-EXTERNAL-BLOCKED');
        }
        if ($app->key === ExternalPresentation::LIVE_KEY && $app->mode !== 'iframe') {
            throw new DeskError('E-EXTERNAL-BLOCKED');
        }
        if ($app->status === 'active' || $app->key !== ExternalPresentation::LIVE_KEY) {
            ExternalPresentation::destination($app);
        }
        $app->save();
    }

    private static function names(ExternalApp $app, mixed $value): void
    {
        $names = DeskInput::bilingual($value, 'names', 120);
        $app->name_zh = $names->zh;
        $app->name_en = $names->en;
    }

    /** @param list<string> $options */
    private static function option(mixed $value, string $field, array $options): string
    {
        if (!is_string($value) || !in_array($value, $options, true)) {
            DeskInput::invalid($field);
        }

        return $value;
    }

    private static function address(ExternalApp $app, string $field, #[\SensitiveParameter] mixed $value): void
    {
        if ($app->key === ExternalPresentation::LIVE_KEY) {
            throw new DeskError('E-EXTERNAL-BLOCKED');
        }
        $address = DeskInput::text($value, $field, 2048);
        if ($field === 'url') {
            $app->url = $address;
            return;
        }
        $app->origin = $address;
    }
}
