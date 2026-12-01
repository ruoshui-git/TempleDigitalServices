<?php

namespace App\Models;

use App\Enums\AgreementStatus;
use App\Models\Concerns\HasDeskPublicId;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $public_id
 * @property int $registration_id
 * @property int $version
 * @property int $submission_version
 * @property AgreementStatus $status
 * @property string $reviewed_pdf_path
 * @property string $reviewed_sha256
 * @property int $reviewed_pages
 * @property string|null $signed_pdf_path
 * @property string|null $signed_sha256
 * @property string|null $certificate
 * @property string $prepared_at
 */
final class AgreementDocument extends Model
{
    use HasDeskPublicId;

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => AgreementStatus::class];
    }
}
