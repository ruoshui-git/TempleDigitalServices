<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\Credential;
use App\CheckCollect\Data\Input;
use App\Enums\CheckStatus;
use App\Enums\GrantCredential;
use App\Enums\GrantKind;
use App\Models\Check;
use App\Models\MemberGrant;
use App\Support\CanonicalJson;
use App\Support\IdempotencyAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use SensitiveParameter;

// The related contract guards are kept together so their ordering is visible.
// @mago-expect lint:cyclomatic-complexity
// @mago-expect lint:too-many-methods
final class MemberCredentials
{
    public static function create(
        Check $check,
        int $version,
        GrantKind $kind,
        GrantCredential $credential,
        ?string $lineage = null,
    ): Credential {
        return self::insert(
            $check,
            $version,
            $kind,
            $credential,
            $lineage ?? (string) Str::ulid(),
            self::encode(random_bytes(32)),
            now()->utc()->addHours(24)->format('Y-m-d H:i:s'),
        );
    }

    // Keep the independently validated scope, revision, and payload explicit at this boundary.
    // @mago-expect lint:excessive-parameter-list
    private static function insert(
        Check $check,
        int $version,
        GrantKind $kind,
        GrantCredential $credential,
        string $lineage,
        #[SensitiveParameter]
        string $token,
        string $expiresAt,
    ): Credential {
        DB::table('member_grants')->insert([
            'check_id' => $check->id,
            'check_version' => $version,
            'kind' => $kind->value,
            'lineage_id' => $lineage,
            'token_hash' => hash('sha256', $token),
            'credential' => $credential->value,
            'expires_at' => $expiresAt,
        ]);

        return new Credential($token, $expiresAt, $lineage);
    }

    public static function find(#[SensitiveParameter] string $token, GrantCredential $kind): MemberGrant
    {
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/', $token) !== 1) {
            ContractError::Scope->fail();
        }

        return (
            MemberGrant::query()
                ->where('token_hash', hash('sha256', $token))
                ->where('credential', $kind->value)
                ->whereNull('revoked_at')
                ->first() ?? ContractError::Scope->fail()
        );
    }

    public static function target(MemberGrant $grant, ?string $publicId = null): Check
    {
        $check = Check::query()->find($grant->check_id) ?? ContractError::Scope->fail();
        if ($publicId !== null && $check->public_id !== $publicId) {
            ContractError::Scope->fail();
        }

        return $check;
    }

    public static function editing(MemberGrant $grant, Check $check): void
    {
        $eligible = match ($grant->kind) {
            GrantKind::Draft => $check->status === CheckStatus::Draft
                && $check->current_version === $grant->check_version,
            GrantKind::Correction => $check->status === CheckStatus::CorrectionRequired
                && CheckVersions::pending($check)?->version === $grant->check_version,
            default => false,
        };
        if (!$eligible || $grant->expires_at <= Input::now() || $grant->replay_until !== null) {
            ContractError::Scope->fail();
        }
    }

    public static function replacement(MemberGrant $grant, Check $check): void
    {
        if (
            $grant->kind !== GrantKind::Replacement
            || $grant->check_version !== $check->current_version
            || $grant->expires_at <= Input::now()
            || $check->status !== CheckStatus::ReplacementRequired && !CheckRecords::closed($check)
        ) {
            ContractError::Scope->fail();
        }
    }

    public static function replacementDraft(MemberGrant $grant, Check $check): void
    {
        if ($grant->kind !== GrantKind::Draft || $check->replaces_check_id === null) {
            ContractError::Scope->fail();
        }
        self::editing($grant, $check);
    }

    public static function submitAccess(MemberGrant $grant, Check $check): ?IdempotencyAccess
    {
        if ($grant->kind === GrantKind::Receipt || $grant->replay_until !== null) {
            if (($grant->replay_until ?? $grant->expires_at) <= Input::now()) {
                ContractError::Scope->fail();
            }

            if ($grant->kind === GrantKind::Receipt) {
                self::receipt($grant, $check);
            }

            return IdempotencyAccess::ReplayOnly;
        }
        self::editing($grant, $check);

        return null;
    }

    public static function expireCheck(Check $check, ?string $exceptLineage = null): void
    {
        $rows = DB::table('member_grants')->where('check_id', $check->id)->whereNull('revoked_at');
        if ($exceptLineage !== null) {
            $rows->where('lineage_id', '!=', $exceptLineage);
        }
        $rows->update(['revoked_at' => Input::now()]);
    }

    public static function revokeEditing(Check $check): void
    {
        DB::table('member_grants')
            ->where('check_id', $check->id)
            ->whereNull('revoked_at')
            ->whereNull('replay_until')
            ->whereIn('kind', [GrantKind::Draft->value, GrantKind::Correction->value])
            ->update(['revoked_at' => Input::now()]);
    }

    public static function redeem(MemberGrant $link, Check $check): Credential
    {
        if ($link->redeemed_at !== null || $link->expires_at <= Input::now()) {
            ContractError::Scope->fail();
        }
        if ($link->kind === GrantKind::Replacement) {
            self::replacement($link, $check);
        } else {
            self::editing($link, $check);
        }
        DB::table('member_grants')->where('id', $link->id)->update(['redeemed_at' => Input::now()]);
        self::expireCheck($check, exceptLineage: $link->lineage_id);

        return self::create($check, $link->check_version, $link->kind, GrantCredential::Cookie, $link->lineage_id);
    }

    public static function complete(MemberGrant $submit, Check $check): Credential
    {
        $expires = now()->utc()->addHours(24)->format('Y-m-d H:i:s');
        DB::table('member_grants')->where('id', $submit->id)->update(['replay_until' => $expires]);

        return self::insert(
            $check,
            $submit->check_version,
            GrantKind::Receipt,
            GrantCredential::Cookie,
            $submit->lineage_id,
            self::receiptToken($submit, $check),
            $expires,
        );
    }

    public static function receipt(MemberGrant $credential, Check $check): Credential
    {
        $token = self::receiptToken($credential, $check);
        $receipt = self::find($token, GrantCredential::Cookie);
        if (
            $receipt->kind !== GrantKind::Receipt
            || $receipt->expires_at <= Input::now()
            || $receipt->lineage_id !== $credential->lineage_id
            || $receipt->check_version !== $credential->check_version
            || $receipt->check_id !== $check->id
        ) {
            ContractError::Scope->fail();
        }

        return new Credential($token, $receipt->expires_at, $receipt->lineage_id);
    }

    private static function receiptToken(MemberGrant $grant, Check $check): string
    {
        $key = config('app.key');
        if (!is_string($key) || $key === '') {
            throw new LogicException('Receipt credentials require a configured application key.');
        }
        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7), true);
            if ($key === false || $key === '') {
                throw new LogicException('Receipt credentials require valid application key material.');
            }
        }
        $tuple = CanonicalJson::encode([$grant->lineage_id, $check->public_id, $grant->check_version]);

        return self::encode(hash_hmac('sha256', "tds-cc-receipt-v1:\n" . $tuple, $key, true));
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
