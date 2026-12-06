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
        $post->user_id = $thread->side_thread_user_id;
        $post->created_at = Carbon::now();

        return $post;
    }
}
