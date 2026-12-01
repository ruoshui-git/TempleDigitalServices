<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\ContractError;
use App\CheckCollect\ContractViolation;
use App\CheckCollect\Data\CheckView;
use App\CheckCollect\Data\Credential;
use App\CheckCollect\Data\Input;
use App\CheckCollect\Data\JsonInput;
use App\CheckCollect\Data\MemberSubmit;
use App\Enums\CheckStatus;
use App\Enums\GrantCredential;
use App\Models\Check;
use App\Support\Idempotency;
use App\Support\IdempotencyAccess;
use App\Support\IdempotencyOutcome;
use App\Support\Locale;
use App\Support\Tx;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use Throwable;

// The related contract guards are kept together so their ordering is visible.
// @mago-expect lint:cyclomatic-complexity
final class MemberSubmission
{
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
        $credential = MemberCredentials::find($token, GrantCredential::Cookie);
        $check = MemberCredentials::target($credential, $id);
        $access = MemberCredentials::submitAccess($credential, $check);
        try {
            $input = $input instanceof MemberSubmit
                ? $input
                : MemberSubmit::from(is_string($input) ? JsonInput::parse($input) : $input);
            $reservation = Idempotency::reserve(
                [
                    'principal_type' => 'member',
                    'principal_id' => $credential->lineage_id,
                    'action' => 'member.submit',
                    'resource_public_id' => $id,
                    'scope_version' => $credential->check_version,
                ],
                $key,
                $input->fingerprint(),
                static function (bool $replay, array $scope) use ($token): ?IdempotencyAccess {
                    $grant = MemberCredentials::find($token, GrantCredential::Cookie);
                    $check = MemberCredentials::target($grant, $scope['resource_public_id']);
                    if (
                        $grant->lineage_id !== $scope['principal_id']
                        || $grant->check_version !== $scope['scope_version']
                    ) {
                        ContractError::Scope->fail();
                    }

                    return MemberCredentials::submitAccess($grant, $check);
                },
            );
        } catch (ContractViolation|ValidationException $error) {
            if ($access === IdempotencyAccess::ReplayOnly) {
                ContractError::Scope->fail();
            }
            throw $error;
        }

        if ($reservation->outcome !== null) {
            return self::submitResult($token, $id, $locale, $reservation->outcome);
        }

        try {
            // Pixel validation and private file IO run outside the database write lock.
            $signatureError = null;
            $path = null;
            try {
                ImageContent::signature($input->signatureBytes);
                $path = PrivateAssets::store('signatures', $input->signatureBytes);
            } catch (ContractViolation $error) {
                $signatureError = $error;
            }
        } catch (Throwable $error) {
            Idempotency::release($reservation);
            throw $error;
        }

        try {
            $outcome = Idempotency::mutate($reservation, static function () use (
                $token,
                $id,
                $locale,
                $input,
                $path,
                $signatureError,
            ): IdempotencyOutcome {
                try {
                    [$grant, $check, $version] = MemberWorkflow::editing($token, $id, $locale, $input->revision);
                    $document = CheckEvidence::acknowledgment($check, $version);
                    if (!hash_equals($document->sha256, $input->reviewDigest)) {
                        ContractError::ReviewStale->fail();
                    }
                    if ($signatureError !== null) {
                        throw $signatureError;
                    }
                    $evidence = CheckEvidence::evidence(
                        $check,
                        $version,
                        $document,
                        null,
                        $path,
                        hash('sha256', $input->signatureBytes),
                    );
                    $check = $check->status === CheckStatus::Draft
                        ? CheckTransitions::apply($check, $grant->lineage_id, 'submit', [
                            ...CheckRecords::duplicate($check),
                            'status' => 'submitted',
                            'submitted_at' => Input::now(),
                            'current_evidence_id' => $evidence,
                        ])
                        : CheckCorrections::installPromotion($check, $version, $evidence, $grant->lineage_id, 'submit');
                    MemberCredentials::complete($grant, $check);

                    return IdempotencyOutcome::success(200, 'receipt', (object) ['reference' => $id]);
                } catch (ValidationException $error) {
                    return IdempotencyOutcome::error('E-VALIDATION', array_keys($error->errors()));
                } catch (ContractViolation $error) {
                    if (in_array(
                        $error->error,
                        [
                            ContractError::ReviewStale,
                            ContractError::StaleRevision,
                            ContractError::AttachmentRequired,
                            ContractError::Signature,
                        ],
                        true,
                    )) {
                        return IdempotencyOutcome::error($error->error->value);
                    }
                    throw $error;
                }
            });

            return self::submitResult($token, $id, $locale, $outcome);
        } finally {
            if ($path !== null) {
                PrivateAssets::deleteUnreferenced([$path]);
            }
        }
    }

    /** @return array{receipt: array{reference: string, instructions: string}, credential: Credential} */
    private static function submitResult(
        #[SensitiveParameter]
        string $token,
        string $id,
        Locale $locale,
        IdempotencyOutcome $outcome,
    ): array {
        return Tx::write(static function () use ($token, $id, $locale, $outcome): array {
            $grant = MemberCredentials::find($token, GrantCredential::Cookie);
            $check = MemberCredentials::target($grant, $id);
            $access = MemberCredentials::submitAccess($grant, $check);
            if (
                $outcome->resultType === 'receipt'
                && ($outcome->reference->reference ?? null) === $id
                && $access === IdempotencyAccess::ReplayOnly
            ) {
                return [
                    'receipt' => CheckView::receipt($check, $locale),
                    'credential' => MemberCredentials::receipt($grant, $check),
                ];
            }
            if ($access === IdempotencyAccess::ReplayOnly || $outcome->errorCode === null) {
                ContractError::Scope->fail();
            }
            if ($outcome->errorCode === 'E-VALIDATION') {
                $fields = [];
                foreach ($outcome->fields as $field) {
                    $fields[$field] = __('check_collect.invalid', ['attribute' => $field]);
                }
                throw ValidationException::withMessages($fields);
            }
            $error = ContractError::from($outcome->errorCode);
            $error->fail(
                in_array($error, [ContractError::ReviewStale, ContractError::StaleRevision], true)
                    ? CheckView::draft($check, $grant->check_version, $locale)
                    : null,
            );
        });
    }
}
