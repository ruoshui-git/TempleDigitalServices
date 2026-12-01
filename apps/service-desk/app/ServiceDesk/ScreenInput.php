<?php

namespace App\ServiceDesk;

use stdClass;

// The response discriminators and their required fields are validated together.
// @mago-expect lint:cyclomatic-complexity
final class ScreenInput
{
    public static function draft(stdClass $input): stdClass
    {
        DeskInput::object($input, ['type', 'origin', 'seq', 'values']);
        if ($input->type !== 'info_request' || !in_array($input->origin, ['manual', 'guided'], true)) {
            DeskInput::invalid('type');
        }
        $input->seq = DeskInput::integer($input->seq, 'seq');

        return (object) [
            'type' => $input->type,
            'origin' => $input->origin,
            'values' => $input->origin === 'manual'
                ? RegistrationInput::preset($input->values)
                : RegistrationInput::registration($input->values, draft: true),
        ];
    }

    public static function response(stdClass $input): void
    {
        if (!in_array($input->origin ?? null, ['manual', 'guided'], true)) {
            DeskInput::invalid('origin');
        }

        $keys = match ([$input->origin, $input->type ?? null, $input->action ?? null]) {
            ['manual', 'info_request', 'submit_info'], ['guided', 'info_request', 'submit_registration'] => ['values'],
            ['manual', 'confirmation', 'confirm'],
            ['manual', 'confirmation', 'request_correction'],
            ['guided', 'confirmation', 'confirm'],
            ['guided', 'confirmation', 'request_correction'],
                => [],
            ['guided', 'document', 'acknowledge_review'] => ['document_public_id', 'sha256', 'last_page'],
            ['guided', 'signature', 'sign'] => ['document_public_id', 'sha256', 'intent', 'signature_png'],
            default => DeskInput::invalid('action'),
        };
        DeskInput::object($input, ['origin', 'type', 'action', 'expected_revision', ...$keys]);
        $input->expected_revision = DeskInput::integer($input->expected_revision, 'expected_revision');

        if (in_array('values', $keys, true)) {
            $input->values = $input->origin === 'manual'
                ? RegistrationInput::preset($input->values, required: true)
                : RegistrationInput::registration($input->values, draft: false);
        }
        if (in_array('document_public_id', $keys, true)) {
            DeskInput::id($input->document_public_id, 'document_public_id');
            if (!is_string($input->sha256) || preg_match('/\A[a-f0-9]{64}\z/', $input->sha256) !== 1) {
                DeskInput::invalid('sha256');
            }
        }
        if ($input->action === 'acknowledge_review') {
            DeskInput::integer($input->last_page, 'last_page');
        }
        if ($input->action === 'sign' && ($input->intent !== true || !is_string($input->signature_png))) {
            DeskInput::invalid('signature_png');
        }
    }
}
