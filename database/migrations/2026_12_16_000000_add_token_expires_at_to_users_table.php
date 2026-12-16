<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record when the stored access token stops being valid, and allow the
     * stored tokens to be cleared.
     *
     * The token endpoint reports a lifetime relative to the moment it
     * answered. Nothing stored that, so the package had no way to tell a live
     * token from a dead one and never refreshed anything.
     *
     * The token columns were also not nullable, which left no way to record
     * that an account's access was withdrawn and its tokens discarded.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('token_expires_at')
                ->nullable()
                ->after('refresh_token');

            $table->text('access_token')
                ->nullable()
                ->change();

            $table->text('refresh_token')
                ->nullable()
                ->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('token_expires_at');
        });
    }
};
