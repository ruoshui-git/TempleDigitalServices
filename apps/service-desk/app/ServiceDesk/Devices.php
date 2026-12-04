<?php

namespace App\ServiceDesk;

use App\Models\Workstation;
use App\Models\WorkstationPairing;
use App\Support\Tx;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Cookie;

// The issuance, expiry and revocation invariants share the same credential store.
// @mago-expect lint:cyclomatic-complexity
final class Devices
{
    public const string COOKIE = '__Host-tds_sd_kiosk';
    public const string ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    /** @return array{code: string, expires_at: string} */
    public static function issue(Workstation $station): array
    {
        return Tx::write(static function () use ($station): array {
            self::retireCodes($station);
            do {
                $code = '';
                for ($i = 0; $i < 8; $i++) {
                    $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
                }
                $hash = hash('sha256', $code);
            } while (WorkstationPairing::query()->where('code_hash', $hash)->exists());

            $pairing = new WorkstationPairing();
            $pairing->workstation_id = $station->id;
            $pairing->code_hash = $hash;
            $pairing->expires_at = Date::now()->utc()->addMinutes(10)->format('Y-m-d H:i:s');
            $pairing->save();

            return ['code' => $code, 'expires_at' => $pairing->expires_at];
        });
    }

    public static function revoke(Workstation $station): void
    {
        Tx::write(static function () use ($station): void {
            self::retireCodes($station);
            Workstation::query()
                ->whereKey($station->id)
                ->update([
                    'device_token_hash' => null,
                    'paired_at' => null,
                    'device_expires_at' => null,
                    'last_seen_at' => null,
                    'battery_level' => null,
                    'battery_charging' => null,
                    'battery_reported_at' => null,
                ]);
        });
    }

    private static function retireCodes(Workstation $station): void
    {
        WorkstationPairing::query()
            ->where('workstation_id', $station->id)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => DeskState::now()]);
    }

    /** @return array{0: Workstation, 1: string, 2: Cookie} */
    public static function pair(#[SensitiveParameter] string $code): array
    {
        return Tx::write(static function () use ($code): array {
            $now = Date::now()->utc();
            $timestamp = $now->format('Y-m-d H:i:s');
            $hash = hash('sha256', $code);
            $pairing = WorkstationPairing::query()->where('code_hash', $hash)->first();
            if (
                $pairing === null
                || !hash_equals($pairing->code_hash, $hash)
                || WorkstationPairing::query()
                    ->whereKey($pairing->id)
                    ->whereNull('consumed_at')
                    ->where('expires_at', '>', $timestamp)
                    ->update(['consumed_at' => $timestamp]) !== 1
            ) {
                throw new DeskError('E-PAIR-CODE');
            }

            $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $expires = $now->addDays(365);
            $station = Workstation::query()->findOrFail($pairing->workstation_id);
            $rotated = $station->device_token_hash !== null;
            $station->device_token_hash = hash('sha256', $token);
            $station->paired_at = $timestamp;
            $station->device_expires_at = $expires->format('Y-m-d H:i:s');
            $station->last_seen_at = $timestamp;
            $station->battery_level = null;
            $station->battery_charging = null;
            $station->battery_reported_at = null;
            $station->save();
            DeskAudit::pairing($station, 'workstation.paired');
            if ($rotated) {
                DeskAudit::pairing($station, 'workstation.credential_rotated');
            }

            return [
                $station,
                $token,
                new Cookie(self::COOKIE, $token, $expires, '/', null, true, true, false, Cookie::SAMESITE_STRICT),
            ];
        });
    }

    public static function fromRequest(Request $request): Workstation
    {
        return self::resolve($request->cookie(self::COOKIE));
    }

    public static function resolve(#[SensitiveParameter] mixed $token, ?int $id = null): Workstation
    {
        if (!is_string($token) || preg_match('/\A[A-Za-z0-9_-]{43}\z/', $token) !== 1) {
            throw new DeskError('E-AUTH');
        }

        $hash = hash('sha256', $token);
        $station = $id === null
            ? Workstation::query()->where('device_token_hash', $hash)->first()
            : Workstation::query()->find($id);
        $matches = hash_equals($station->device_token_hash ?? str_repeat('0', 64), $hash);
        if (
            !$matches
            || $station === null
            || $station->device_expires_at === null
            || $station->device_expires_at <= DeskState::now()
        ) {
            throw new DeskError('E-AUTH');
        }

        return $station;
    }

    public static function heartbeat(Request $request, Workstation $station): Workstation
    {
        $now = Date::now()->utc();
        $cutoff = $now->subSeconds(5)->format('Y-m-d H:i:s');
        if ($station->last_seen_at !== null && $station->last_seen_at > $cutoff) {
            return $station;
        }

        return Tx::write(static function () use ($request, $station, $cutoff, $now): Workstation {
            $current = self::resolve($request->cookie(self::COOKIE), $station->id);
            if ($current->last_seen_at === null || $current->last_seen_at <= $cutoff) {
                $current->last_seen_at = $now->format('Y-m-d H:i:s');
                self::recordBattery($current, $request->headers->all('TDS-Kiosk-Battery'));
                $current->save();
            }

            return $current;
        });
    }

    /** @param list<string|null> $headers */
    private static function recordBattery(Workstation $station, #[SensitiveParameter] array $headers): void
    {
        if (
            count($headers) !== 1
            || $headers[0] === null
            || preg_match('/\A(100|[1-9]?[0-9]);(charging|discharging)\z/', $headers[0], $matches) !== 1
        ) {
            return;
        }

        $station->battery_level = (int) $matches[1];
        $station->battery_charging = $matches[2] === 'charging';
        $station->battery_reported_at = $station->last_seen_at;
    }
}
