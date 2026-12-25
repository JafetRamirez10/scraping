<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum SequenceCancelReason: string implements HasLabel
{
    case NoEngagement = 'no_engagement';
    case Bounce = 'bounce';
    case Complaint = 'complaint';
    case Unsubscribe = 'unsubscribe';
    case Reply = 'reply';
    case FollowUpStopped = 'follow_up_stopped';
    case Manual = 'manual';
    case NoNextStep = 'no_next_step';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::NoEngagement => 'Sin interacción',
            self::Bounce => 'Rebote',
            self::Complaint => 'Queja',
            self::Unsubscribe => 'Baja',
            self::Reply => 'Respuesta',
            self::FollowUpStopped => 'Seguimiento detenido',
            self::Manual => 'Manual',
            self::NoNextStep => 'Sin paso siguiente',
        };
    }
}
