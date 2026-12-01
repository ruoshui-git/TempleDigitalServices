<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\CheckValues;
use App\CheckCollect\Data\CheckView;
use App\CheckCollect\Data\Credential;
use App\CheckCollect\Data\Input;
use App\Enums\CheckStatus;
use App\Enums\GrantCredential;
use App\Enums\GrantKind;
use App\Enums\PhotoSide;
use App\Models\Check;
use App\Models\CheckVersion;
use App\Models\Location;
use App\Models\MemberGrant;
use App\Models\User;
use App\Support\Locale;
use App\Support\Tx;
use Illuminate\Support\Str;
use SensitiveParameter;

// The related contract guards are kept together so their ordering is visible.
// @mago-expect lint:too-many-methods
final class MemberWorkflow
{
    /** @return array{draft: array<string, mixed>, credential: Credential} */
    public function start(string $slug, Locale $locale): array
    {
        $result = Tx::write(
            static function () use ($slug, $locale): array {
                $location = Location::query()
                    ->where('slug', $slug)
                    ->where('active', true)
                    ->first() ?? ContractError::Scope->fail();
                $paths = DraftPurge::purgeLocked();

                return [self::newDraft($location, $locale, (string) Str::ulid()), $paths];
            },
            static fn(array $committed) => DraftPurge::clean($committed[1]),
        );

        return $result[0];
    }

    /** @return array{draft: array<string, mixed>, credential: Credential} */
    public function startReplacement(#[SensitiveParameter] string $token, string $id, Locale $locale): array
    {
        $result = Tx::write(
            static function () use ($token, $id, $locale): array {
                $grant = MemberCredentials::find($token, GrantCredential::Cookie);
                $predecessor = MemberCredentials::target($grant, $id);
                MemberCredentials::replacement($grant, $predecessor);
                $location = Location::query()->findOrFail($predecessor->location_id);
                if (!$location->active) {
                    ContractError::Scope->fail();
                }
                $paths = DraftPurge::purgeLocked();
                CheckRecords::successorGuard($predecessor, issuedGrant: true);
                $draft = self::newDraft($location, $locale, $grant->lineage_id, $predecessor);
                MemberCredentials::expireCheck($predecessor);

                return [$draft, $paths];
            },
            static fn(array $committed) => DraftPurge::clean($committed[1]),
        );

        return $result[0];
    }

    /** @return array{draft: array<string, mixed>, credential: Credential} */
    private static function newDraft(
        Location $location,
        Locale $locale,
        string $lineage,
        ?Check $predecessor = null,
    ): array {
        MemberLimits::location($location->id);
        $check = CheckRecords::create($location, $lineage, (string) Str::ulid(), CheckValues::empty(), $predecessor);
        $cookie = MemberCredentials::create($check, 1, GrantKind::Draft, GrantCredential::Cookie, $lineage);
        History::check($check, $lineage, $predecessor === null ? 'create' : 'replacement_start');

        return ['draft' => CheckView::draft($check, 1, $locale), 'credential' => $cookie];
    }

    /** @return array{url: string, expires_at: string, revision: int} */
    public function issue(User $actor, string $id, int $revision, GrantKind $kind, mixed $reason): array
    {
        return Tx::write(static function () use ($actor, $id, $revision, $kind, $reason): array {
            $check = CheckTransitions::guarded($actor, $id, $revision);
            $status = match ($kind) {
                GrantKind::Correction => CheckStatus::CorrectionRequired,
                GrantKind::Replacement => CheckStatus::ReplacementRequired,
                default => Input::invalid('kind'),
            };
            if ($check->status !== $status) {
                ContractError::Transition->fail();
            }
            $reason = Input::text($reason, 'reason', 500);
            $version = $kind === GrantKind::Correction
                ? CheckVersions::stage($check, $actor)
                : CheckVersions::version($check);
            $link = MemberCredentials::create($check, $version->version, $kind, GrantCredential::Link);
            $changed = CheckTransitions::apply($check, $actor, 'issue_grant', [], $reason);

            return [
                'url' => '/s/c/' . $link->token(),
                'expires_at' => $link->expiresAt,
                'revision' => $changed->revision,
            ];
        });
    }

    public function redeem(#[SensitiveParameter] string $token): Credential
    {
        return Tx::write(static function () use ($token): Credential {
            $link = MemberCredentials::find($token, GrantCredential::Link);
            $check = MemberCredentials::target($link);
            $credential = MemberCredentials::redeem($link, $check);
            History::audit($link->lineage_id, 'check', $check->public_id, 'redeem', [
                'version' => $link->check_version,
            ]);

            return $credential;
        });
    }

    /** @return array{kind: 'correction', draft_url: string, affected_fields: list<string>}|array{kind: 'replacement', start_url: string}|array{kind: 'replacement_resume', draft_url: string} */
    public function fix(#[SensitiveParameter] string $token): array
    {
        return Tx::read(static function () use ($token): array {
            $grant = MemberCredentials::find($token, GrantCredential::Cookie);
            $check = MemberCredentials::target($grant);
            if ($grant->kind === GrantKind::Replacement) {
                MemberCredentials::replacement($grant, $check);

                return ['kind' => 'replacement', 'start_url' => '/s/replacements/' . $check->public_id . '/drafts'];
            }
            if ($grant->kind === GrantKind::Draft) {
                MemberCredentials::replacementDraft($grant, $check);

                return ['kind' => 'replacement_resume', 'draft_url' => '/s/drafts/' . $check->public_id];
            }
            if ($grant->kind !== GrantKind::Correction) {
                ContractError::Scope->fail();
            }
            MemberCredentials::editing($grant, $check);

            return [
                'kind' => 'correction',
                'draft_url' => '/s/drafts/' . $check->public_id,
                'affected_fields' => History::correctionFields($check),
            ];
        });
    }

    /** @return array{reference: string, instructions: string} */
    public function receipt(#[SensitiveParameter] string $token, Locale $locale, ?string $id = null): array
    {
        $grant = MemberCredentials::find($token, GrantCredential::Cookie);
        $check = MemberCredentials::target($grant, $id);
        if ($grant->kind !== GrantKind::Receipt) {
            ContractError::Scope->fail();
        }
        MemberCredentials::receipt($grant, $check);

        return CheckView::receipt($check, $locale);
    }

    /** @return array{MemberGrant, Check, CheckVersion} */
    public static function editing(
        #[SensitiveParameter]
        string $token,
        string $id,
        Locale $locale,
        ?int $revision = null,
    ): array {
        $grant = MemberCredentials::find($token, GrantCredential::Cookie);
        $check = MemberCredentials::target($grant, $id);
        MemberCredentials::editing($grant, $check);
        if ($revision !== null && $check->revision !== $revision) {
            ContractError::StaleRevision->fail(CheckView::draft($check, $grant->check_version, $locale));
        }
        CheckRecords::freezeGuard($check);

        return [$grant, $check, CheckVersions::version($check, $grant->check_version)];
    }

    /** @return array{draft: array<string, mixed>, expires_at: string} */
    public function draft(#[SensitiveParameter] string $token, string $id, Locale $locale): array
    {
        [$grantId, $draft] = Tx::read(static function () use ($token, $id, $locale): array {
            [$grant, $check, $version] = self::editing($token, $id, $locale);

            return [$grant->id, CheckView::draft($check, $version->version, $locale)];
        });

        // Consult a fresh snapshot before disclosing the result of the original read.
        [$grant] = Tx::read(static fn() => self::editing($token, $id, $locale));
        if ($grant->id !== $grantId) {
            ContractError::Scope->fail();
        }

        return ['draft' => $draft, 'expires_at' => $grant->expires_at];
    }

    /** @return array<string, mixed> */
    public function edit(
        #[SensitiveParameter]
        string $token,
        string $id,
        Locale $locale,
        int $revision,
        mixed $input,
    ): array {
        return Tx::write(static function () use ($token, $id, $locale, $revision, $input): array {
            [$grant, $check, $version] = self::editing($token, $id, $locale, $revision);
            $changes = CheckValues::member($input);
            if ($changes === []) {
                return CheckView::draft($check, $version->version, $locale);
            }
            CheckCorrections::activePurpose($changes, $version);
            if (array_key_exists('purpose_category_id', $changes)) {
                $changes['custom_purpose'] = null;
            }
            CheckVersions::editVersion($version, $changes);
            $check = CheckTransitions::apply(
                $check,
                $grant->lineage_id,
                'edit',
                $check->status === CheckStatus::Draft ? CheckRecords::projection($changes) : [],
            );

            return CheckView::draft($check, $version->version, $locale);
        });
    }

    /** @return array<string, mixed> */
    // Keep the independently validated scope, revision, and payload explicit at this boundary.
    // @mago-expect lint:excessive-parameter-list
    public function photo(
        #[SensitiveParameter]
        string $token,
        string $id,
        Locale $locale,
        int $revision,
        PhotoSide $side,
        #[SensitiveParameter]
        string $raw,
    ): array {
        self::editing($token, $id, $locale, $revision);
        $normalized = ImageContent::normalizePhoto($raw);

        return PrivateAssets::publish('images', $normalized['bytes'], static function (string $path) use (
            $token,
            $id,
            $locale,
            $revision,
            $side,
            $normalized,
        ): array {
            [$grant, $check, $version] = self::editing($token, $id, $locale, $revision);
            $metadata = CheckCorrections::photoMetadata($normalized, $path);
            CheckVersions::replacePhoto($version, $side, $metadata, $grant->lineage_id);
            $check = CheckTransitions::apply($check, $grant->lineage_id, 'photo', [], fields: [$side->value]);
            unset($metadata['path']);

            return [
                'check_version' => $version->version,
                'revision' => $check->revision,
                'photo' => ['side' => $side->value, 'mime' => 'image/jpeg', ...$metadata],
            ];
        });
    }

    /** @return array{payload: array<string, mixed>, review_digest: string} */
    public function review(#[SensitiveParameter] string $token, string $id, Locale $locale, int $revision): array
    {
        // Acquire a consistent check/version/slot view as one SQLite snapshot.
        return Tx::write(static function () use ($token, $id, $locale, $revision): array {
            [, $check, $version] = self::editing($token, $id, $locale, $revision);
            $document = CheckEvidence::acknowledgment($check, $version);

            return ['payload' => $document->jsonSerialize(), 'review_digest' => $document->sha256];
        });
    }

    /** @return array{receipt: array{reference: string, instructions: string}, credential: Credential} */
    public function submit(
        #[SensitiveParameter]
        string $token,
        string $id,
        Locale $locale,
        #[SensitiveParameter]
        ?string $key,
        #[SensitiveParameter]
        mixed $input,
    ): array {
        return new MemberSubmission()->submit($token, $id, $locale, $key, $input);
    }
}
