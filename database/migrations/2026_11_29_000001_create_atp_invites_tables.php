<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('atp-appview.index.connection');
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('atp_invites', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            // issued by the app, gifted to an account, or earned by one.
            $table->string('source', 16)->default('issued');
            // The account holding the code, null for the app's own.
            $table->string('owner_did')->nullable()->index();
            // Who issued it in the app: an operator or a user.
            $table->nullableMorphs('issued_by');
            // The one account it is meant for, if any.
            $table->string('for_did')->nullable();
            $table->unsignedInteger('max_uses')->default(1);
            $table->unsignedInteger('uses')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->timestamps();
        });

        Schema::connection($this->getConnection())->create('atp_invite_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invite_id')->constrained('atp_invites')->cascadeOnDelete();
            $table->string('did')->index();
            // sign_in with an existing account, or sign_up on the app's PDS.
            $table->string('path', 16);
            $table->timestamp('used_at');
        });

        Schema::connection($this->getConnection())->create('atp_access', function (Blueprint $table) {
            $table->string('did')->primary();
            $table->string('handle')->nullable();
            // waiting, admitted or revoked.
            $table->string('state', 16)->index();
            // How it came in: invite, operator, existing, hosted or waitlist.
            $table->string('via', 16)->nullable();
            $table->foreignId('invite_id')->nullable()->constrained('atp_invites')->nullOnDelete();
            $table->boolean('invites_allowed')->default(true);
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('admitted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['state', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('atp_access');
        Schema::connection($this->getConnection())->dropIfExists('atp_invite_uses');
        Schema::connection($this->getConnection())->dropIfExists('atp_invites');
    }
};
