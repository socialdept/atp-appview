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
        Schema::connection($this->getConnection())->table('atp_invites', function (Blueprint $table) {
            // The app user a code is meant for, before they have an account.
            $table->nullableMorphs('user');
            // Whether the code also exists on the hosting feature's PDS, so it
            // works for a sign-up there.
            $table->boolean('on_pds')->default(false);
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->table('atp_invites', function (Blueprint $table) {
            $table->dropMorphs('user');
            $table->dropColumn('on_pds');
        });
    }
};
