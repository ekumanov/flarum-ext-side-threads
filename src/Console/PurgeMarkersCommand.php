<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Console;

use Ekumanov\SideThreads\Post\SideThreadStartedPost;
use Flarum\Console\AbstractCommand;
use Illuminate\Database\ConnectionInterface;

/**
 * Removes the "continued in a side thread" markers. Run it before disabling
 * the extension for good: without it, Flarum no longer knows the post type.
 * Side threads themselves stay, as ordinary discussions in the destination tag.
 */
class PurgeMarkersCommand extends AbstractCommand
{
    public function __construct(
        protected ConnectionInterface $db
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('side-threads:purge-markers')
            ->setDescription('Delete every side thread marker post (before uninstalling).');
    }

    protected function fire(): int
    {
        $count = $this->db->table('posts')->where('type', SideThreadStartedPost::$type)->delete();

        $this->info("Deleted $count marker post(s).");

        return 0;
    }
}
