<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function getConnection(): ?string
    {
        return config('atp-appview.hosting.database.connection');
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('atp_host_moderation_events', function (Blueprint $table) {
            $table->id();
            // account, record or blob, and its identifier: a DID, an at:// URI, or did/cid.
            $table->string('subject_type', 16);
            $table->string('subject', 512);
            // The account the subject belongs to, so one account's history is one query.
            $table->string('did')->index();
            $table->string('cid')->nullable();
            // note, tag, untag, takedown, restore or delete.
            $table->string('action', 32);
            $table->string('tag', 64)->nullable();
            $table->text('reason')->nullable();
            // Who or what acted: a user, a rule class, or the system.
            $table->string('causer_type')->nullable();
            $table->string('causer_id')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at');

            $table->index(['subject_type', 'subject', 'created_at']);
            $table->index(['did', 'action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('atp_host_moderation_events');
    }
};
