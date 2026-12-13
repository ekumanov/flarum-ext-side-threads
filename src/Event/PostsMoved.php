<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Event;

use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\User\User;

/**
 * Posts moved between a discussion and one of its side threads, either way.
 * No core post event fires for a move, so anything caching discussion pages
 * listens for this one. The property names follow fof/move-posts' event, so
 * listeners written for that one read this one too.
 */
class PostsMoved
{
    /**
     * @param Post[] $posts
     */
    public function __construct(
        public array $posts,
        public Discussion $sourceDiscussion,
        public Discussion $targetDiscussion,
        public User $actor
    ) {
    }
}
