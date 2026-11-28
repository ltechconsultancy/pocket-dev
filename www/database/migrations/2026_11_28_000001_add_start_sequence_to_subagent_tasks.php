<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A finished sub-agent conversation can be resumed with a new task.
 *
 * start_sequence = the highest message sequence in the child conversation when the
 * task started. The task's output is everything the agent wrote after that point,
 * so a resumed task reports its own answer, not the whole conversation again.
 * NULL (fresh spawns and tasks created before this column) = all messages.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subagent_tasks', function (Blueprint $table) {
            $table->unsignedInteger('start_sequence')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subagent_tasks', function (Blueprint $table) {
            $table->dropColumn('start_sequence');
        });
    }
};
