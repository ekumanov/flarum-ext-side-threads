<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

// A member whose replies in ONE discussion go to his side thread of it, while
// he replies normally everywhere else. Next to the global flag on users.
return Migration::createTable('side_thread_flags', function (Blueprint $table) {
    $table->unsignedInteger('discussion_id');
    $table->unsignedInteger('user_id');
    $table->unsignedInteger('flagged_by')->nullable();
    $table->dateTime('flagged_at');

    $table->primary(['discussion_id', 'user_id']);
    // Every check is "is this actor flagged anywhere / here".
    $table->index('user_id');

    $table->foreign('discussion_id')->references('id')->on('discussions')->cascadeOnDelete();
    $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
    $table->foreign('flagged_by')->references('id')->on('users')->nullOnDelete();
});
