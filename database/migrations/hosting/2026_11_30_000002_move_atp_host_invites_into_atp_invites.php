<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The hosting feature's invites move into the invites feature's tables, so
 * one code works for a sign-up on the PDS and a sign-in with any account.
 * Each claim becomes a use, and each claimed account is let in through the
 * code it used. Hosted accounts point at the moved codes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $host = Schema::connection($this->hostConnection());

        if (! $host->hasTable('atp_host_invites')) {
            return;
        }

        $old = DB::connection($this->hostConnection())->table('atp_host_invites')->orderBy('id')->get();
        $invites = DB::connection($this->invitesConnection());
        $ids = [];

        foreach ($old as $row) {
            $ids[$row->id] = $invites->table('atp_invites')->insertGetId([
                'code' => $row->code,
                'source' => $row->invited_by_type !== null ? 'issued' : 'signup',
                'issued_by_type' => $row->invited_by_type,
                'issued_by_id' => $row->invited_by_id,
                'user_type' => $row->user_type,
                'user_id' => $row->user_id,
                'max_uses' => 1,
                'uses' => $row->claimed_at !== null ? 1 : 0,
                'expires_at' => $row->expires_at,
                'disabled_at' => $row->disabled_at,
                'on_pds' => true,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ]);

            if ($row->claimed_at !== null && $row->did !== null) {
                $invites->table('atp_invite_uses')->insert(['invite_id' => $ids[$row->id], 'did' => $row->did, 'path' => 'sign_up', 'used_at' => $row->claimed_at]);
                $invites->table('atp_access')->updateOrInsert(['did' => $row->did], [
                    'state' => 'admitted',
                    'via' => 'invite',
                    'invite_id' => $ids[$row->id],
                    'admitted_at' => $row->claimed_at,
                    'created_at' => $row->claimed_at,
                    'updated_at' => $row->claimed_at,
                ]);
            }
        }

        // Hosted accounts point at the moved codes. The link is kept by id,
        // since the two tables may live on different connections.
        $host->table('atp_host_accounts', function (Blueprint $table) {
            $table->dropForeign(['invite_id']);
        });

        foreach ($ids as $from => $to) {
            DB::connection($this->hostConnection())->table('atp_host_accounts')->where('invite_id', $from)->update(['invite_id' => $to]);
        }

        $host->drop('atp_host_invites');
    }

    public function down(): void
    {
        $host = Schema::connection($this->hostConnection());

        $host->create('atp_host_invites', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->nullableMorphs('user');
            $table->nullableMorphs('invited_by');
            $table->timestamp('expires_at');
            $table->string('did')->nullable()->index();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->timestamps();
            $table->index(['claimed_at', 'disabled_at', 'expires_at']);
        });

        $invites = DB::connection($this->invitesConnection());
        $ids = [];

        foreach ($invites->table('atp_invites')->where('on_pds', true)->orderBy('id')->get() as $row) {
            $use = $invites->table('atp_invite_uses')->where('invite_id', $row->id)->orderBy('id')->first();
            $ids[$row->id] = DB::connection($this->hostConnection())->table('atp_host_invites')->insertGetId([
                'code' => $row->code,
                'user_type' => $row->user_type,
                'user_id' => $row->user_id,
                'invited_by_type' => $row->issued_by_type,
                'invited_by_id' => $row->issued_by_id,
                'expires_at' => $row->expires_at ?? $row->created_at,
                'did' => $use?->did,
                'claimed_at' => $use?->used_at,
                'disabled_at' => $row->disabled_at,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ]);
        }

        foreach ($ids as $from => $to) {
            DB::connection($this->hostConnection())->table('atp_host_accounts')->where('invite_id', $from)->update(['invite_id' => $to]);
        }

        DB::connection($this->hostConnection())->table('atp_host_accounts')->whereNotIn('invite_id', array_values($ids) ?: [0])->update(['invite_id' => null]);

        $host->table('atp_host_accounts', function (Blueprint $table) {
            $table->foreign('invite_id')->references('id')->on('atp_host_invites')->nullOnDelete();
        });
    }

    private function hostConnection(): ?string
    {
        return config('atp-appview.hosting.database.connection');
    }

    private function invitesConnection(): ?string
    {
        return config('atp-appview.index.connection');
    }
};
