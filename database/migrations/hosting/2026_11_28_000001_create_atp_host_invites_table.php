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
        Schema::connection($this->getConnection())->create('atp_host_invites', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            // The user the code was issued for, in managed sign-ups, and who issued it, in invite sign-ups.
            $table->nullableMorphs('user');
            $table->nullableMorphs('invited_by');
            $table->timestamp('expires_at');
            // The account that signed up with the code, once the application has claimed it.
            $table->string('did')->nullable()->index();
            $table->timestamp('claimed_at')->nullable();
            // Disabled on the PDS after it expired unused.
            $table->timestamp('disabled_at')->nullable();
            $table->timestamps();

            $table->index(['claimed_at', 'disabled_at', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('atp_host_invites');
    }
};
