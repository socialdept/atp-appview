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
        Schema::connection($this->getConnection())->create('atp_host_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('did')->unique();
            $table->string('handle')->nullable();
            // As the PDS last reported them, from the firehose or appview:host:sync.
            $table->boolean('active')->default(true);
            $table->string('status')->nullable();
            $table->nullableMorphs('user');
            $table->foreignId('invite_id')->nullable()->constrained('atp_host_invites')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('atp_host_accounts');
    }
};
