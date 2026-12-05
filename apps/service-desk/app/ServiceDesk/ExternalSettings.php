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
            ->where('key', '<>', ExternalPresentation::RETIRED_KEY)
            ->orderBy('key')
            ->get()
            ->map(static function (ExternalApp $app) use ($admin): array {
                $availability = ExternalPresentation::availability($app);
                $dto = [
                    'key' => $app->key,
                    'names' => ['zh' => $app->name_zh, 'en' => $app->name_en],
                    'mode' => 'iframe',
                    'status' => $admin || $availability === 'ready' ? $app->status : 'blocked',
                    'note' => $app->note,
                    'view_only' => ExternalPresentation::viewOnly($app),
                ];
                if ($admin) {
                    [$dto['url'], $dto['origin']] = ExternalPresentation::address($app);
                    $dto['availability'] = $availability;
                }

                return $dto;
            })
            ->all();
    }

    public static function create(User $actor, stdClass $input): void
    {
        DeskInput::object($input, [
            'key',
            ...array_values(array_diff(self::FIELDS, ['origin'])),
            ...(property_exists($input, 'origin') ? ['origin'] : []),
        ]);
        $key = DeskInput::text($input->key, 'key', 40);
        if (!self::validKey($key)) {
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

    public static function validKey(string $key): bool
    {
        return $key !== ExternalPresentation::RETIRED_KEY && preg_match('/\A[a-z][a-z0-9-]{0,39}\z/', $key) === 1;
    }

    /** @param array<string, mixed> $changes */
    private static function save(ExternalApp $app, #[\SensitiveParameter] array $changes): void
    {
        self::apply($app, $changes);
        if ($app->status === 'active') {
            ExternalPresentation::destination($app);
        }
        $app->save();
    }

    /** @param array<string, mixed> $changes */
    public static function apply(ExternalApp $app, #[\SensitiveParameter] array $changes): void
    {
        foreach ($changes as $field => $value) {
            match ($field) {
                'names' => self::names($app, $value),
                'note' => $app->note = DeskInput::nullableText($value, $field, 500),
                'mode' => $app->mode = self::option($value, $field, ['iframe']),
                'status' => $app->status = self::option($value, $field, ['active', 'blocked']),
                'url' => self::link($app, $value),
                'origin' => null,
                default => DeskInput::invalid('body'),
            };
        }

        if (
            array_key_exists('origin', $changes)
            && (!is_string($changes['origin']) || $changes['origin'] !== $app->origin)
        ) {
            DeskInput::invalid('origin');
        }

        $copy = implode("\n", [$app->name_zh, $app->name_en, $app->note ?? '']);
        $host = '(?:[a-z0-9-]+\.)*chmeetings\.com\.?(?::[0-9]+)?';
        if (preg_match("~https?://{$host}(?![a-z0-9.-])|(?<![a-z0-9.-]){$host}[/?#]~i", $copy) === 1) {
            throw new DeskError('E-EXTERNAL-BLOCKED');
        }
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

    private static function link(ExternalApp $app, #[\SensitiveParameter] mixed $value): void
    {
        if (!is_string($value)) {
            DeskInput::invalid('url');
        }
        $url = DeskInput::nullableText($value, 'url', 2048);
        $origin = $url === null ? null : ExternalOrigins::origin($url);
        if ($url !== null && $origin === null) {
            DeskInput::invalid('url');
        }

        $app->url = $url;
        $app->origin = $origin;
    }
}
