<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema) {
        $schema->table('discussions', function (Blueprint $table) {
            // The discussion a side thread branches off. SET NULL rather than
            // CASCADE: deleting a source deletes its side threads through
            // Eloquent (so tag counts and events stay right); this is only the
            // safety net for a row deleted behind Flarum's back.
            $table->unsignedInteger('side_thread_source_id')->nullable();
            // The member whose replies the side thread collects. Non-null marks
            // a discussion as a side thread.
            $table->unsignedInteger('side_thread_user_id')->nullable();

            $table->foreign('side_thread_source_id')->references('id')->on('discussions')->nullOnDelete();
            $table->foreign('side_thread_user_id')->references('id')->on('users')->cascadeOnDelete();

            // One side thread per (source, member). Also settles two first
            // replies racing each other: the loser re-reads the winner's row.
            $table->unique(['side_thread_source_id', 'side_thread_user_id']);
        });
    },
    'down' => function (Builder $schema) {
        $schema->table('discussions', function (Blueprint $table) {
            $table->dropForeign(['side_thread_source_id']);
            $table->dropForeign(['side_thread_user_id']);
            $table->dropUnique(['side_thread_source_id', 'side_thread_user_id']);
            $table->dropColumn(['side_thread_source_id', 'side_thread_user_id']);
        });
    },
];
