<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('push_tokens', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->uuid('installation_id')->nullable()->after('user_id');
            $table->index(['installation_id', 'provider']);
        });
    }

    public function down(): void
    {
        DB::table('push_tokens')->whereNull('user_id')->delete();

        Schema::table('push_tokens', function (Blueprint $table) {
            $table->dropIndex(['installation_id', 'provider']);
            $table->dropColumn('installation_id');
            $table->dropForeign(['user_id']);
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
