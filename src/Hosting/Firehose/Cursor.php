<?php

namespace SocialDept\AtpAppview\Hosting\Firehose;

use Illuminate\Support\Facades\DB;

/**
 * Where appview:host:listen is in the PDS's firehose, kept in atp_host_cursors.
 */
class Cursor
{
    public function __construct(
        private readonly string $name = 'firehose',
        private readonly ?string $connection = null,
    ) {
    }

    public function get(): ?int
    {
        $seq = DB::connection($this->connection)->table('atp_host_cursors')->where('name', $this->name)->value('seq');

        return $seq === null ? null : (int) $seq;
    }

    public function set(int $seq): void
    {
        DB::connection($this->connection)->table('atp_host_cursors')->upsert(
            [['name' => $this->name, 'seq' => $seq, 'updated_at' => now()]],
            ['name'],
            ['seq', 'updated_at'],
        );
    }

    public function forget(): void
    {
        DB::connection($this->connection)->table('atp_host_cursors')->where('name', $this->name)->delete();
    }
}
