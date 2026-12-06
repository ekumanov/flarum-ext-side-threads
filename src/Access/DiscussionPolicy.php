<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Access;

use Ekumanov\SideThreads\SideThreads;
use Flarum\Discussion\Discussion;
use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;

class DiscussionPolicy extends AbstractPolicy
{
    public function __construct(
        protected SideThreads $sideThreads
    ) {
    }

    /**
     * Replying in a side thread needs the same right as replying in its
     * source: a locked or restricted source locks its side threads too.
     */
    public function reply(User $actor, Discussion $discussion)
    {
        if (! SideThreads::isSideThread($discussion) || $discussion->side_thread_source_id === null) {
            return null;
        }

        // The relation caches on the instance: reply is asked several times
        // per request (permission check, then canReply on serialization).
        $source = $discussion->sideThreadSource;

        if (! $source || ! $actor->can('reply', $source)) {
            return $this->deny();
        }

        return null;
    }

    // The member can't rename, re-tag, hide or delete his side threads
    // (as their author he otherwise could). Moderators still can.

    public function rename(User $actor, Discussion $discussion)
    {
        return $this->lockedForMember($actor, $discussion);
    }

    public function tag(User $actor, Discussion $discussion)
    {
        if ($denied = $this->lockedForMember($actor, $discussion)) {
            return $denied;
        }

        // Nor take the destination tag off his own new discussions.
        if (
            SideThreads::isSideThreaded($actor)
            && (int) $discussion->user_id === (int) $actor->id
            && ($tag = $this->sideThreads->tag())
            && $discussion->tags->contains('id', $tag->id)
        ) {
            return $this->deny();
        }

        return null;
    }

    public function hide(User $actor, Discussion $discussion)
    {
        return $this->lockedForMember($actor, $discussion);
    }

    public function delete(User $actor, Discussion $discussion)
    {
        return $this->lockedForMember($actor, $discussion);
    }

    private function lockedForMember(User $actor, Discussion $discussion)
    {
        return (int) $discussion->side_thread_user_id === (int) $actor->id && $actor->exists
            ? $this->deny()
            : null;
    }
}
