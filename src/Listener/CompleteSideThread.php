<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Listener;

use Ekumanov\SideThreads\Post\SideThreadStartedPost;
use Ekumanov\SideThreads\SideThreads;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Started;
use Flarum\Post\Event\Posted;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * When the first reply lands in a new side thread: make it the thread's first
 * post, announce the thread as started (so tag counts and anything listening
 * for new discussions see it), and leave the marker in the source.
 */
class CompleteSideThread
{
    public function __construct(
        protected Dispatcher $events
    ) {
    }

    public function handle(Posted $event): void
    {
        $post = $event->post;
        $thread = $post->discussion;

        if (! $thread instanceof Discussion || ! SideThreads::isSideThread($thread) || $thread->first_post_id !== null) {
            return;
        }

        $thread->setFirstPost($post);
        $thread->setLastPost($post);
        $thread->save();

        $this->events->dispatch(new Started($thread, $post->user));

        if ($source = Discussion::query()->find($thread->side_thread_source_id)) {
            SideThreadStartedPost::mark($source, $thread)->save();
        }
    }
}
