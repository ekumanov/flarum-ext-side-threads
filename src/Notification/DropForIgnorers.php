<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Notification;

use Ekumanov\SideThreads\Access\HiddenAuthors;
use Ekumanov\SideThreads\SideThreads;
use Flarum\Discussion\Discussion;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Post\Post;
use Flarum\User\User;

/**
 * No notifications reach the ignorers of a side-threaded member when they come
 * from him or are about something in his side threads (say, a mention of an
 * ignorer posted there by someone else). Mostly the subjects would be invisible
 * to them anyway; this also keeps the emails from going out.
 */
class DropForIgnorers
{
    public function __construct(
        protected HiddenAuthors $hiddenAuthors
    ) {
    }

    /**
     * @param User[] $recipients
     * @return User[]
     */
    public function __invoke(BlueprintInterface $blueprint, array $recipients): array
    {
        $members = [];

        if (SideThreads::isSideThreaded($from = $blueprint->getFromUser())) {
            $members[] = $from;
        }

        $subject = $blueprint->getSubject();
        $discussion = match (true) {
            $subject instanceof Post => $subject->discussion,
            $subject instanceof Discussion => $subject,
            default => null,
        };

        if ($discussion && SideThreads::isSideThread($discussion) && ($member = User::query()->find($discussion->side_thread_user_id))) {
            $members[] = $member;
        }

        $drop = [];
        foreach ($members as $member) {
            foreach ($this->hiddenAuthors->ignorersOf($member) as $id) {
                $drop[$id] = true;
            }
        }

        if (! $drop) {
            return $recipients;
        }

        return array_values(array_filter($recipients, fn (User $user) => ! isset($drop[$user->id])));
    }
}
