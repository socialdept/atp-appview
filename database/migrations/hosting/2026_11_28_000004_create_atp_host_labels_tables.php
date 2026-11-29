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
        $schema = Schema::connection($this->getConnection());

        $schema->create('atp_host_labelers', function (Blueprint $table) {
            $table->string('did')->primary();
            $table->string('endpoint');
            // Its #atproto_label key, as a did:key, for checking signatures.
            $table->string('key')->nullable();
            // The last seq read from its subscribeLabels stream.
            $table->unsignedBigInteger('cursor')->nullable();
            // Whether it answers queryLabels with wildcard patterns. Null until asked.
            $table->boolean('wildcards')->nullable();
            $table->timestamps();
        });

        $schema->create('atp_host_labels', function (Blueprint $table) {
            $table->id();
            // The labeler's DID. Kept short so the unique key on src, uri and val fits MySQL's 3,072 bytes.
            $table->string('src', 120);
            $table->string('uri', 512);
            // The account the label is about, itself or one of its records.
            $table->string('did')->index();
            $table->string('cid')->nullable();
            $table->string('val', 128);
            $table->timestamp('cts');
            $table->timestamp('exp')->nullable();
            $table->timestamps();

            $table->unique(['src', 'uri', 'val']);
            $table->index(['did', 'val', 'cts']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('atp_host_labels');
        Schema::connection($this->getConnection())->dropIfExists('atp_host_labelers');
    }
};
