<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class DeviceSetupController
{
    public function __invoke(Request $request): Response
    {
        $fingerprint = config('tds.site_ca_sha256');

        return Inertia::render('DeviceSetup', [
            'kiosk_url' => $request->getSchemeAndHttpHost() . '/kiosk',
            'setup_url' => self::setupUrl(config('tds.device_setup_url')),
            'ca_sha256' => is_string($fingerprint) && preg_match('/\A[0-9a-f]{64}\z/i', $fingerprint) === 1
                ? strtoupper($fingerprint)
                : null,
        ]);
    }

    private static function setupUrl(mixed $value): ?string
    {
        if (!is_string($value) || str_contains($value, '\\') || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($value);

        return $parts !== false
        && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
        && ($parts['path'] ?? '') === '/device-setup/'
        && ($parts['user'] ?? null) === null
            ? $value
            : null;
    }
}
