<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EmailQuality;
use App\Enums\EmailSource;
use App\Enums\ProspectOutcome;
use App\Enums\ProspectStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Prospect extends Model
{
    protected $attributes = [
        'disable_step_1' => 0,
        'disable_step_2' => 0,
        'disable_step_3' => 0,
    ];

    protected $fillable = [
        'category_id',
        'company_name',
        'website_url',
        'email',
        'email_quality',
        'email_source',
        'status',
        'outcome',
        'outcome_at',
        'unsubscribed_at',
        'bounce_count',
        'disable_step_1',
        'disable_step_2',
        'disable_step_3',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'status' => ProspectStatus::class,
            'outcome' => ProspectOutcome::class,
            'outcome_at' => 'datetime',
            'email_quality' => EmailQuality::class,
            'email_source' => EmailSource::class,
            'unsubscribed_at' => 'datetime',
            'disable_step_1' => 'boolean',
            'disable_step_2' => 'boolean',
            'disable_step_3' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function sequence(): HasOne
    {
        return $this->hasOne(ProspectSequence::class);
    }

    public function emails(): HasMany
    {
        return $this->hasMany(ProspectEmail::class);
    }

    public function isStepDisabled(int $step): bool
    {
        return match ($step) {
            1 => (bool) $this->disable_step_1,
            2 => (bool) $this->disable_step_2,
            3 => (bool) $this->disable_step_2 || (bool) $this->disable_step_3,
            default => false,
        };
    }

    public function hasReplied(): bool
    {
        if ($this->relationLoaded('emails')) {
            return $this->emails->contains(
                static fn (ProspectEmail $email): bool => $email->replied_at !== null
            );
        }

        return $this->emails()->whereNotNull('replied_at')->exists();
    }

    public function stopsFollowUpEmails(): bool
    {
        return $this->outcome?->stopsEmails() === true;
    }

    public function isContactable(): bool
    {
        if ($this->stopsFollowUpEmails()) {
            return false;
        }

        if ($this->unsubscribed_at !== null) {
            return false;
        }

        if ($this->hasReplied()) {
            return false;
        }

        return ! in_array($this->status, [
            ProspectStatus::Unsubscribed,
            ProspectStatus::Bounced,
            ProspectStatus::Invalid,
            ProspectStatus::NoEngagement,
        ], true);
    }
}
