<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Listener;

use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Deleted;

/**
 * Deleting a discussion for good deletes its side threads the same way, so tag
 * counts and everything else listening for deletions stays right. (Hiding a
 * discussion needs nothing: its side threads become invisible with it.)
 */
class DeleteSideThreadsWithSource
{
    public function handle(Deleted $event): void
    {
        Discussion::query()
            ->where('side_thread_source_id', $event->discussion->id)
            ->get()
            ->each(fn (Discussion $thread) => $thread->delete());
    }
}
