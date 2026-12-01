<?php

namespace App\Enums;

enum EvidenceKind: string
{
    case MemberAck = 'member_ack';
    case StaffAttestation = 'staff_attestation';
}
