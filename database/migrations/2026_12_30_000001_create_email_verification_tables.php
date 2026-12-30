<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contract shared with the external SMTP verifier. All datetimes are UTC.
 * The verifier writes these tables directly; Laravel only reads them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_verifications', function (Blueprint $table): void {
            $table->id();
            $table->string('email', 191)->unique();
            $table->string('result', 32);
            $table->string('reason', 64)->nullable();
            $table->string('smtp_code', 16)->nullable();
            $table->string('decision', 32);
            $table->dateTime('checked_at');
            $table->dateTime('expires_at');
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
        });

        Schema::create('verifier_heartbeats', function (Blueprint $table): void {
            $table->string('name', 64)->primary();
            $table->dateTime('beat_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('verifier_heartbeats');
        Schema::dropIfExists('email_verifications');
    }
};
