<?php

namespace App\ServiceDesk;

use App\Enums\ScreenType;
use App\Models\ManualAsset;
use App\Models\ServiceSession;
use App\Models\User;
use App\Support\Tx;
use Illuminate\Support\Str;
use stdClass;

final class Presentations
{
    /** @return array<string, mixed> */
    public static function show(User $actor, string $id, ScreenType $type, stdClass $input): array
    {
        return Tx::write(static function () use ($actor, $id, $type, $input): array {
            $session = Sessions::session($actor, $id);
            Sessions::authorizeActive($actor, $session, $input->reason, $input->expected_revision);

            $source = $input->payload;
            $payload = match ($type) {
                ScreenType::Document => self::manualDocument($source),
                ScreenType::ExternalApp => ExternalPresentation::payload($source),
                default => $source,
            };
            self::pause($actor, $session);
            $screen = self::manual($type, $payload);
            if ($type === ScreenType::ExternalApp) {
                $screen->launch_consumed_at = null;
                $screen->return_requested_at = null;
                $screen->external_completed_at = null;
            }
            $session->screen = $screen;
            $session->draft = null;
            $session->draft_seq = 0;
            $session->response = null;
            $session->revision++;
            $session->save();

            SessionEvents::record($session, $actor, 'screen.presented', [
                'screen_id' => $screen->screen_id,
                'type' => $type->value,
                'origin' => 'manual',
            ]);
            DeskAudit::presentation($actor, $session);

            return DeskState::staff($session);
        });
    }

    private static function pause(User $actor, ServiceSession $session): void
    {
        $registration = SessionRecords::openRegistration($session);
        if ($registration === null || $registration->paused || !$registration->state->awaitsKiosk()) {
            return;
        }
        if ($session->screen->origin !== 'guided') {
            throw new DeskError('E-TRANSITION', DeskState::staff($session));
        }

        $registration->paused = true;
        $registration->paused_payload = (object) [
            'type' => $session->screen->type,
            'payload' => $session->screen->payload,
        ];
        $registration->revision++;
        $registration->save();
        SessionRecords::registrationEvent($actor, $session, $registration);
    }

    private static function manualDocument(stdClass $payload): stdClass
    {
        $asset = ManualAsset::query()->where('public_id', $payload->document_public_id)->first() ?? throw new DeskError(
            'E-SCOPE',
        );

        return (object) [
            'document' => self::manualAsset($asset),
            'documents' => [$asset->public_id],
            'title' => $payload->title,
        ];
    }

    /** @return array{document_public_id: string, sha256: string, mime: string, pages: int|null} */
    public static function manualAsset(ManualAsset $asset): array
    {
        return [
            'document_public_id' => $asset->public_id,
            'sha256' => $asset->sha256,
            'mime' => $asset->mime,
            'pages' => $asset->pages,
        ];
    }

    public static function manual(
        ScreenType $type,
        stdClass $payload,
        ?string $id = null,
        ?string $now = null,
    ): stdClass {
        return (object) [
            'screen_id' => $id ?? strtoupper((string) Str::ulid()),
            'type' => $type->value,
            'origin' => 'manual',
            'payload' => $payload,
            'presented_at' => $now ?? DeskState::now(),
        ];
    }
}
