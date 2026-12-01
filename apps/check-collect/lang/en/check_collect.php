<?php

return [
    'invalid' => 'The :attribute field is invalid.',
    'receipt' => 'Submitted. Please place the original check in the collection box. Registration is complete after the collector verifies it.',
    'intents' => [
        'member' => 'I reviewed the check registration details and photos above and confirm this submission.',
        'staff' => 'I attest that I recorded this check using the information shown.',
        'handover' => 'I handed the original checks and signed report to the secretary.',
    ],
    'errors' => [
        'E-AUTH' => 'Sign in to continue.',
        'E-SCOPE' => 'This record or file is unavailable.',
        'E-CAPABILITY' => 'Your role does not have permission for this action.',
        'E-STALE-REVISION' => 'This record changed. Review the latest version.',
        'E-TRANSITION' => 'This action is unavailable in the current state.',
        'E-REVIEW-STALE' => 'Review the current check details and photos again.',
        'E-IMG-SIZE' => 'The photo exceeds the upload size limit.',
        'E-IMG-FORMAT' => 'Use an accessible JPEG, PNG, or WebP photo.',
        'E-IMG-RESOLUTION' => 'The photo resolution is outside the allowed range.',
        'E-IMG-LIMIT' => 'This photo slot has reached its upload limit for this version.',
        'E-ATTACHMENT-REQUIRED' => 'Upload the required check photo before continuing.',
        'E-SIGNATURE' => 'Draw your signature again.',
        'E-DUPLICATE' => 'Resolve the possible duplicate before accepting the check.',
        'E-SUCCESSOR' => 'Check the current status of the original check and its replacement.',
        'E-BATCH-FROZEN' => 'This batch is frozen. Reopen it if it is still prepared.',
        'E-REPORT-REVISION' => 'Review and select an eligible report revision.',
    ],
];
