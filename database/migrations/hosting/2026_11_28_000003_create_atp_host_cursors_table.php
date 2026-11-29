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
        Schema::connection($this->getConnection())->create('atp_host_cursors', function (Blueprint $table) {
            $table->string('name')->primary();
            $table->unsignedBigInteger('seq');
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('atp_host_cursors');
    }
};
