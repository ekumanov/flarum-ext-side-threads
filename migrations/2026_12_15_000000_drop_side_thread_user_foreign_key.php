<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/*
 * side_thread_user_id cascaded on delete: deleting the member deleted his
 * side threads, and core's discussion foreign key then deleted every post in
 * them, other members' replies and moved posts included. Core keeps a deleted
 * member's posts (author set to null), so side threads must survive too.
 *
 * SET NULL won't do: a non-null side_thread_user_id is what marks a discussion
 * as a side thread, and makes it inherit its source's visibility. So the
 * column keeps the deleted member's id, with no foreign key. The index the
 * foreign key used stays, for lookups by member.
 */
return [
    'up' => function (Builder $schema) {
        $schema->table('discussions', function (Blueprint $table) {
            $table->dropForeign(['side_thread_user_id']);
        });
    },
    'down' => function (Builder $schema) {
        $schema->table('discussions', function (Blueprint $table) {
            // Fails while a side thread of a deleted member exists, on purpose:
            // putting the cascade back would delete it with its replies.
            $table->foreign('side_thread_user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    },
];
