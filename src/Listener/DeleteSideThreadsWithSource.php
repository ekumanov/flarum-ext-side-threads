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
use Illuminate\Contracts\Events\Dispatcher;
use WeakMap;

/**
 * Deleting a discussion for good.
 *
 * A source takes its side threads with it, and they go the way a moderator's
 * delete would: their Deleted events are dispatched, so tag counts, user
 * discussion counts and everything else listening for deletions stays right.
 * (Hiding a discussion needs nothing: its side threads become invisible with
 * it.)
 *
 * A side thread takes its marker in the source with it, so no marker is left
 * pointing at a discussion that no longer exists.
 *
 * This hangs on Eloquent's own deleting/deleted, not on the Deleted event:
 * that one is dispatched (by the API, if at all) only after the row is gone,
 * and by then the foreign key has already set the side threads'
 * side_thread_source_id to NULL. So the side threads are looked up while the
 * source still exists, and deleted once its delete went through. Eloquent's
 * events fire on every path, the API's and a plain $discussion->delete().
 */
class DeleteSideThreadsWithSource
{
    /** @var WeakMap<Discussion, int[]> */
    private WeakMap $pending;

    public function __construct(
        protected Dispatcher $events
    ) {
        $this->pending = new WeakMap();
    }

    public function subscribe(Dispatcher $events): void
    {
        $events->listen('eloquent.deleting: '.Discussion::class, $this->whenDeleting(...));
        $events->listen('eloquent.deleted: '.Discussion::class, $this->whenDeleted(...));
    }

    public function whenDeleting(Discussion $discussion): void
    {
        $ids = Discussion::query()
            ->where('side_thread_source_id', $discussion->id)
            ->pluck('id')
            ->all();

        if ($ids) {
            $this->pending[$discussion] = $ids;
        }
    }

    public function whenDeleted(Discussion $discussion): void
    {
        if (SideThreads::isSideThread($discussion) && $discussion->side_thread_source_id) {
            $this->removeMarkers($discussion);
        }

        if (! isset($this->pending[$discussion])) {
            return;
        }

        $ids = $this->pending[$discussion];
        unset($this->pending[$discussion]);

        Discussion::query()->whereIn('id', $ids)->get()->each(function (Discussion $thread) {
            $thread->delete();

            $events = $thread->releaseEvents();

            // An empty side thread (its reply was rejected, see SweepCommand)
            // was never announced as started, so nothing ever counted it.
            if ($thread->first_post_id === null) {
                return;
            }

            foreach ($events as $event) {
                $this->events->dispatch($event);
            }
        });
    }

    private function removeMarkers(Discussion $thread): void
    {
        // Post subclasses share the posts table with no type scope of their
        // own: without the type condition this would match his comments too.
        SideThreadStartedPost::query()
            ->where('type', SideThreadStartedPost::$type)
            ->where('discussion_id', $thread->side_thread_source_id)
            ->where('user_id', $thread->side_thread_user_id)
            ->get()
            ->filter(fn (SideThreadStartedPost $marker) => (int) ($marker->content['threadId'] ?? 0) === (int) $thread->id)
            ->each(fn (SideThreadStartedPost $marker) => $marker->delete());
    }
}
