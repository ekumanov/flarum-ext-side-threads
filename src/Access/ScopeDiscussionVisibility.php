<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Access;

use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Two rules on discussion visibility:
 *
 * 1. A side thread is visible only to whoever can see the discussion it
 *    branches off. It carries only the destination tag, so without this a side
 *    thread of a restricted (say, staff-only) discussion would be readable by
 *    anyone who can see that tag.
 * 2. Discussions authored by a side-threaded member the actor ignores are not
 *    visible to the actor. His side threads are authored by him, so they go
 *    with it.
 *
 * Posts follow: core only shows posts of visible discussions.
 */
class ScopeDiscussionVisibility
{
    /**
     * Rule 1 nests a "visible discussions" query in this very scope. Inside it
     * the rule is replaced by "not a side thread" (a source never is one),
     * which is both correct and what stops the recursion.
     */
    private static int $depth = 0;

    public function __construct(
        protected HiddenAuthors $hiddenAuthors
    ) {
    }

    public function __invoke(User $actor, Builder $query): void
    {
        if ($hidden = $this->hiddenAuthors->for($actor)) {
            $query->whereNotIn('discussions.user_id', $hidden);
        }

        if (self::$depth > 0) {
            $query->whereNull('discussions.side_thread_user_id');

            return;
        }

        $query->where(function (Builder $query) use ($actor) {
            $query->whereNull('discussions.side_thread_user_id')
                ->orWhereIn('discussions.side_thread_source_id', function ($sub) use ($actor) {
                    $sub->select('discussions.id')->from('discussions');

                    self::$depth++;

                    try {
                        Discussion::query()->setQuery($sub)->whereVisibleTo($actor);
                    } finally {
                        self::$depth--;
                    }
                });

            // A side thread whose source is gone (deleted outside Flarum):
            // staff only, until someone deletes or re-homes it.
            if ($actor->hasPermission('discussion.hide')) {
                $query->orWhere(function (Builder $query) {
                    $query->whereNotNull('discussions.side_thread_user_id')
                        ->whereNull('discussions.side_thread_source_id');
                });
            }
        });
    }
}
