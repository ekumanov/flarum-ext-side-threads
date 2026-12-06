<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Access;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use WeakMap;

/**
 * The side-threaded members an actor ignores: the authors whose posts and
 * discussions that actor must not see at all. Read once per actor instance
 * (in effect, once per request).
 *
 * Ordinary ignores are left to fof/ignore-users, which only collapses posts in
 * the browser; this goes further only for members a moderator side-threaded.
 */
class HiddenAuthors
{
    /** @var WeakMap<User, list<int>>|null */
    private static ?WeakMap $ids = null;

    public function __construct(
        protected ConnectionInterface $db
    ) {
    }

    /**
     * @return list<int>
     */
    public function for(User $actor): array
    {
        if ($actor->isGuest()) {
            return [];
        }

        self::$ids ??= new WeakMap();

        return self::$ids[$actor] ??= $this->db->table('ignored_user')
            ->join('users', 'users.id', '=', 'ignored_user.ignored_user_id')
            ->where('ignored_user.user_id', $actor->id)
            ->whereNotNull('users.side_threaded_at')
            ->pluck('ignored_user.ignored_user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * The users who ignore $member, if $member is side-threaded.
     *
     * @return list<int>
     */
    public function ignorersOf(User $member): array
    {
        if ($member->side_threaded_at === null) {
            return [];
        }

        return $this->db->table('ignored_user')
            ->where('ignored_user_id', $member->id)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Forget what's held: after an ignore or the side-thread flag changed.
     */
    public static function flush(): void
    {
        self::$ids = null;
    }
}
