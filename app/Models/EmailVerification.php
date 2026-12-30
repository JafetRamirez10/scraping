<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmailVerification extends Model
{
    protected $table = 'email_verifications';

    protected $fillable = [
        'email',
        'result',
        'reason',
        'smtp_code',
        'decision',
        'checked_at',
        'expires_at',
    ];
}
