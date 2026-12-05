<?php

namespace App\ServiceDesk;

use App\Models\ExternalApp;
use App\Support\Tx;
use RuntimeException;

final class ExternalLinkTransfer
{
    public static function export(string $file): void
    {
        $entries = [];
        foreach (ExternalApp::query()->orderBy('key')->cursor() as $app) {
            if (!ExternalOrigins::isChMeetings($app->origin)) {
                continue;
            }
            $entries[] = [
                'key' => $app->key,
                'names' => ['zh' => $app->name_zh, 'en' => $app->name_en],
                'url' => $app->url,
                'origin' => $app->origin,
                'status' => $app->status,
                'note' => $app->note,
            ];
        }

        $json = json_encode($entries, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::validate($json);
        $mask = umask(0o077);
        try {
            $handle = fopen($file, 'xb');
        } finally {
            umask($mask);
        }
        if ($handle === false) {
            throw new RuntimeException('Could not create the external links file.');
        }
        try {
            if (fwrite($handle, $json) !== strlen($json) || !fflush($handle)) {
                throw new RuntimeException('Could not write the external links file.');
            }
        } finally {
            fclose($handle);
        }
    }

    public static function import(string $file): void
    {
        $json = file_get_contents($file);
        if ($json === false) {
            throw new RuntimeException('Could not read the external links file.');
        }
        $apps = self::validate($json);
        Tx::write(static function () use ($apps): void {
            foreach ($apps as $app) {
                $current = ExternalApp::query()->find($app->key);
                if ($current === null) {
                    $app->save();
                    continue;
                }
                $current->setRawAttributes($app->getAttributes());
                $current->public_id = $current->newUniqueId();
                $current->save();
            }
        });
    }

    /** @return list<ExternalApp> */
    private static function validate(#[\SensitiveParameter] string $json): array
    {
        $entries = json_decode($json, depth: 8, flags: JSON_THROW_ON_ERROR);
        if (!is_array($entries)) {
            DeskInput::invalid('body');
        }
        $apps = [];
        $seen = [];
        foreach ($entries as $entry) {
            $entry = DeskInput::object($entry, ['key', 'names', 'url', 'origin', 'status', 'note']);
            $key = $entry->key;
            if (!is_string($key) || !ExternalSettings::validKey($key) || array_key_exists($key, $seen)) {
                DeskInput::invalid('key');
            }
            $seen[$key] = true;
            $app = new ExternalApp();
            $app->key = $key;
            $app->mode = 'iframe';
            unset($entry->key);
            ExternalSettings::apply($app, (array) $entry);
            if (!ExternalPresentation::viewOnly($app)) {
                DeskInput::invalid('url');
            }
            $apps[] = $app;
        }

        return $apps;
    }
}
