<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Console;

use Carbon\Carbon;
use Flarum\Console\AbstractCommand;
use Flarum\Discussion\Discussion;

/**
 * A side thread is created just before the reply that fills it is saved. When
 * a later check rejects that reply (anti-spam, say), the empty side thread
 * stays behind, invisible (no first post) and reused by the next reply. Ones
 * nobody reused within a day are removed.
 *
 * Their Deleted events are deliberately not dispatched: an empty side thread
 * was never announced as started, so no tag ever counted it, and counting it
 * off now would push the destination tag's discussion_count below the truth.
 */
class SweepCommand extends AbstractCommand
{
    protected function configure(): void
    {
        $this->setName('side-threads:sweep')
            ->setDescription('Delete empty side threads left by replies that were rejected.');
    }

    protected function fire(): int
    {
        $count = 0;

        Discussion::query()
            ->whereNotNull('side_thread_user_id')
            ->whereNull('first_post_id')
            ->where('created_at', '<', Carbon::now()->subDay())
            ->get()
            ->each(function (Discussion $thread) use (&$count) {
                $thread->delete();
                $count++;
            });

        $this->info("Deleted $count empty side thread(s).");

        return 0;
    }
}
