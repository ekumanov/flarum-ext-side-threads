<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Where a side-threaded member's replies go, and the side threads themselves.
 */
class SideThreads
{
    public const SETTING_TAG = 'ekumanov-side-threads.tag_id';
    public const SETTING_TAG_NEW_DISCUSSIONS = 'ekumanov-side-threads.tag_new_discussions';
    public const SETTING_PUBLIC_BADGE = 'ekumanov-side-threads.public_badge';
    public const PERMISSION = 'ekumanov-side-threads.edit-mode';

    private ?Tag $tag = null;
    private bool $tagResolved = false;

    public function __construct(
        protected SettingsRepositoryInterface $settings
    ) {
    }

    public static function isSideThreaded(?User $user): bool
    {
        return $user !== null && $user->exists && $user->side_threaded_at !== null;
    }

    public static function isSideThread(Discussion $discussion): bool
    {
        return $discussion->side_thread_user_id !== null;
    }

    /**
     * The destination tag, or null while none is configured (or it was
     * deleted): with no tag the extension routes nothing.
     */
    public function tag(): ?Tag
    {
        if (! $this->tagResolved) {
            $id = (int) $this->settings->get(self::SETTING_TAG);
            $this->tag = $id > 0 ? Tag::query()->find($id) : null;
            $this->tagResolved = true;
        }

        return $this->tag;
    }

    /**
     * Whether a reply by $actor to $discussion belongs in a side thread.
     */
    public function routes(User $actor, Discussion $discussion): bool
    {
        return self::isSideThreaded($actor)
            && $discussion->exists
            // Not a new discussion's own first post.
            && $discussion->first_post_id !== null
            // Not inside a side thread (his own or anyone else's): no nesting.
            && ! self::isSideThread($discussion)
            // Private conversations are between their recipients.
            && ! $discussion->is_private
            // His own discussions: whoever ignores him can't see them anyway.
            && (int) $discussion->user_id !== (int) $actor->id
            && $this->tag() !== null;
    }

    public function find(Discussion $source, User $member): ?Discussion
    {
        return Discussion::query()
            ->where('side_thread_source_id', $source->id)
            ->where('side_thread_user_id', $member->id)
            ->first();
    }

    /**
     * The member's side thread of $source, created (empty, with no first post
     * yet) when it doesn't exist. The reply that is about to be saved becomes
     * its first post; see CompleteSideThread.
     */
    public function findOrCreate(Discussion $source, User $member): Discussion
    {
        if ($thread = $this->find($source, $member)) {
            return $thread;
        }

        $thread = new Discussion();
        $thread->title = $source->title;
        $thread->created_at = Carbon::now();
        $thread->user_id = $member->id;
        $thread->side_thread_source_id = $source->id;
        $thread->side_thread_user_id = $member->id;
        $thread->setRelation('user', $member);

        try {
            $thread->save();
        } catch (UniqueConstraintViolationException) {
            // A concurrent first reply created it a moment ago.
            return $this->find($source, $member);
        }

        $thread->tags()->attach($this->tag()->id);

        return $thread;
    }
}
