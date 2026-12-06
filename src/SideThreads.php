<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads;

use Carbon\Carbon;
use Ekumanov\SideThreads\Access\SideThreadSources;
use Flarum\Discussion\Discussion;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use WeakMap;

/**
 * Where a side-threaded member's replies go, and the side threads themselves.
 */
class SideThreads
{
    public const SETTING_TAG = 'ekumanov-side-threads.tag_id';
    public const SETTING_TAG_NEW_DISCUSSIONS = 'ekumanov-side-threads.tag_new_discussions';
    public const SETTING_PUBLIC_BADGE = 'ekumanov-side-threads.public_badge';
    public const PERMISSION = 'ekumanov-side-threads.edit-mode';
    public const FLAGS_TABLE = 'side_thread_flags';

    private ?Tag $tag = null;
    private bool $tagResolved = false;

    /**
     * Per-discussion flags, memoized on the model instance: one request asks
     * several times (reply permission, routing, serialization). Keyed by the
     * instance, so a long-running queue worker never reads a stale list.
     *
     * @var WeakMap<Discussion, int[]>|null
     */
    private static ?WeakMap $flagged = null;

    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected ConnectionInterface $db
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
     * Ids of the members flagged in this discussion only.
     *
     * @return int[]
     */
    public function flaggedUserIds(Discussion $discussion): array
    {
        self::$flagged ??= new WeakMap();

        if (! $discussion->exists) {
            return [];
        }

        return self::$flagged[$discussion] ??= $this->db->table(self::FLAGS_TABLE)
            ->where('discussion_id', $discussion->id)
            ->orderBy('flagged_at')
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function isFlaggedIn(Discussion $discussion, ?User $user): bool
    {
        return $user !== null && $user->exists
            && in_array((int) $user->id, $this->flaggedUserIds($discussion), true);
    }

    /**
     * Whether a per-discussion flag for $member makes sense here. Not where
     * routing never applies, and not for a member flagged globally (the
     * per-discussion row would be inert).
     */
    public function canBeFlaggedIn(Discussion $discussion, User $member): bool
    {
        return $this->takesSideThreads($discussion)
            && $member->exists
            && ! self::isSideThreaded($member)
            && (int) $discussion->user_id !== (int) $member->id;
    }

    public function flag(Discussion $discussion, User $member, User $by): void
    {
        $this->db->table(self::FLAGS_TABLE)->insertOrIgnore([
            'discussion_id' => $discussion->id,
            'user_id' => $member->id,
            'flagged_by' => $by->id,
            'flagged_at' => Carbon::now(),
        ]);

        self::$flagged?->offsetUnset($discussion);
    }

    public function unflag(Discussion $discussion, User $member): void
    {
        $this->db->table(self::FLAGS_TABLE)
            ->where('discussion_id', $discussion->id)
            ->where('user_id', $member->id)
            ->delete();

        self::$flagged?->offsetUnset($discussion);
    }

    /**
     * Whether a reply by $actor to $discussion belongs in a side thread: he is
     * flagged globally or in this discussion, and the discussion takes side
     * threads at all.
     */
    public function routes(User $actor, Discussion $discussion): bool
    {
        // Never his own discussions: whoever ignores him can't see them anyway.
        if (! $actor->exists || (int) $discussion->user_id === (int) $actor->id || ! $this->takesSideThreads($discussion)) {
            return false;
        }

        // Global flag first: the flags query runs only for everyone else.
        return self::isSideThreaded($actor) || $this->isFlaggedIn($discussion, $actor);
    }

    /**
     * Whether replies to $discussion can be routed to a side thread at all.
     */
    public function takesSideThreads(Discussion $discussion): bool
    {
        return $discussion->exists
            // Not a new discussion's own first post.
            && $discussion->first_post_id !== null
            // Not inside a side thread (his own or anyone else's): no nesting.
            && ! self::isSideThread($discussion)
            // Private conversations are between their recipients.
            && ! $discussion->is_private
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
            SideThreadSources::flush();

            return $this->find($source, $member);
        }

        $thread->tags()->attach($this->tag()->id);

        // Visibility checks earlier in this request didn't know this source.
        SideThreadSources::flush();

        return $thread;
    }
}
