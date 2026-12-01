<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use Laravel\Fortify\Http\Requests\VerifyEmailRequest;

final class VerifyStaffEmail extends VerifyEmailRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $publicId = $this->route('id');
        $emailHash = $this->route('hash');

        return (
            $user instanceof User
            && is_string($publicId)
            && is_string($emailHash)
            && hash_equals($user->public_id, $publicId)
            && hash_equals(sha1($user->getEmailForVerification()), $emailHash)
        );
    }
}
