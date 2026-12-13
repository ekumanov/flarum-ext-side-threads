<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

// A post a moderator moved out of its discussion into a side thread, and the
// number it had there: "Move back" puts it in exactly the same place. The row
// goes when the post moves back (or is deleted).
return Migration::createTable('side_thread_moves', function (Blueprint $table) {
    $table->unsignedInteger('post_id')->primary();
    $table->unsignedInteger('source_discussion_id');
    $table->unsignedInteger('original_number');
    $table->unsignedInteger('moved_by')->nullable();
    $table->dateTime('moved_at');

    $table->index('source_discussion_id');

    $table->foreign('post_id')->references('id')->on('posts')->cascadeOnDelete();
    $table->foreign('source_discussion_id')->references('id')->on('discussions')->cascadeOnDelete();
    $table->foreign('moved_by')->references('id')->on('users')->nullOnDelete();
});
