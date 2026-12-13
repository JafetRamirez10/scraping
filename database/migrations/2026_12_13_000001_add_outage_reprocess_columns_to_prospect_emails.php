<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks prospect emails re-sent by prospecting:outage-reprocess (idempotency, daily cap, breakers).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prospect_emails', function (Blueprint $table): void {
            $table->timestamp('reprocessed_at')->nullable();
            $table->string('reprocess_mailer', 32)->nullable();
            $table->index('reprocessed_at');
        });
    }

    public function down(): void
    {
        Schema::table('prospect_emails', function (Blueprint $table): void {
            $table->dropIndex(['reprocessed_at']);
            $table->dropColumn(['reprocessed_at', 'reprocess_mailer']);
        });
    }
};
