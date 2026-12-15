<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Post;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Post\AbstractEventPost;
use Flarum\User\User;
use Illuminate\Support\Collection;

/**
 * The marker left in a source discussion where a member's side thread starts:
 * "X continued in a side thread". Authored by the member, so whoever ignores
 * him doesn't see it either. Event posts don't bump the discussion.
 *
 * @property array{threadId: int} $content
 */
class SideThreadStartedPost extends AbstractEventPost
{
    public static string $type = 'sideThreadStarted';

    public static function mark(Discussion $source, Discussion $thread): static
    {
        $post = new static();
        $post->content = ['threadId' => (int) $thread->id];
        $post->discussion_id = $source->id;
        // A deleted member keeps his side threads (the column has no foreign
        // key): a marker placed after that has no author, like his old ones.
        $post->user_id = User::query()->whereKey($thread->side_thread_user_id)->exists() ? $thread->side_thread_user_id : null;
        $post->created_at = Carbon::now();

        return $post;
    }

    /**
     * The markers of one side thread in its source. Not narrowed by author:
     * a deleted member's markers keep no user_id.
     *
     * @return Collection<int, static>
     */
    public static function of(int $sourceId, Discussion $thread): Collection
    {
        // Post subclasses share the posts table with no type scope of their
        // own: without the type condition this would match comments too.
        return static::query()
            ->where('type', static::$type)
            ->where('discussion_id', $sourceId)
            ->get()
            ->filter(fn (self $marker) => (int) ($marker->content['threadId'] ?? 0) === (int) $thread->id)
            ->values()
            ->toBase();
    }
}
