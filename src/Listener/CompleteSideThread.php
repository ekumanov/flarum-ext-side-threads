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
 * After the member's reply lands in his side thread.
 *
 * The first reply: make it the side thread's first post, announce the side
 * thread as started (so tag counts and anything listening for new discussions
 * see it), and leave the marker in the source.
 *
 * Every later reply of his: the source keeps exactly one marker, and it stays
 * where readers of the source will meet it. If others have posted in the source
 * since the marker, it moves to the end; if not, it stays where it is, so his
 * replies never stack up links in the source. Event posts don't bump the
 * discussion either way.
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

        if (! $thread instanceof Discussion || ! SideThreads::isSideThread($thread)) {
            return;
        }

        if ($thread->first_post_id === null) {
            $thread->setFirstPost($post);
            $thread->setLastPost($post);
            $thread->save();

            $this->events->dispatch(new Started($thread, $post->user));
        } elseif ((int) $post->user_id !== (int) $thread->side_thread_user_id) {
            // Others answering him inside the side thread don't move the marker.
            return;
        }

        $source = $thread->side_thread_source_id ? Discussion::query()->find($thread->side_thread_source_id) : null;

        if ($source) {
            $this->placeMarker($source, $thread);
        }
    }

    private function placeMarker(Discussion $source, Discussion $thread): void
    {
        $markers = SideThreadStartedPost::query()
            ->where('discussion_id', $source->id)
            ->where('user_id', $thread->side_thread_user_id)
            ->get()
            ->filter(fn (SideThreadStartedPost $marker) => (int) ($marker->content['threadId'] ?? 0) === (int) $thread->id);

        $current = $markers->sortByDesc('number')->first();

        if ($current && ! $source->posts()->where('number', '>', $current->number)->exists()) {
            return;
        }

        $markers->each(fn (SideThreadStartedPost $marker) => $marker->delete());

        SideThreadStartedPost::mark($source, $thread)->save();
    }
}
