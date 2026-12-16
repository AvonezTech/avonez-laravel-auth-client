<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * This table used to be created only when the configured scope contained
     * "organization". The branches table constrains organization_id against
     * it, so skipping it never produced a working install, and the
     * organizations:read-all scope now reaches this table without any
     * sign-in scope being configured at all. The table is always created.
     */
    public function up(): void
    {
        if (Schema::hasTable('organizations')) {
            return;
        }

        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('avonez_id')
                ->unique();
            $table->string('slug');
            $table->string('type');
            $table->string('status');
            $table->string('email')
                ->nullable();
            $table->string('phone')
                ->nullable();
            $table->string('website')
                ->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('organizations');
    }
};
