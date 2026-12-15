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
     * Rule 1 asks which sources are visible through this very scope. Inside
     * that query the rule is replaced by "not a side thread" (a source never
     * is one), which is both correct and what stops the recursion.
     */
    private static int $depth = 0;

    public function __construct(
        protected HiddenAuthors $hiddenAuthors,
        protected SideThreadSources $sources
    ) {
    }

    public function __invoke(User $actor, Builder $query): void
    {
        if ($hidden = $this->hiddenAuthors->for($actor)) {
            // NOT IN alone drops rows whose author was deleted (NULL).
            $query->where(fn ($q) => $q->whereNull('discussions.user_id')->orWhereNotIn('discussions.user_id', $hidden));
        }

        if (self::$depth > 0) {
            $query->whereNull('discussions.side_thread_user_id');

            return;
        }

        // No side thread anywhere: rule 1 has nothing to hide.
        if (! $this->sources->for($actor)['any']) {
            return;
        }

        // Which of those sources the actor can see, resolved once per request
        // with one small query. Nesting the full "visible discussions" query
        // in here instead cost every request ~5 ms of PHP (all visibility
        // scopes rebuilt inside every discussion query), for <1 ms of SQL.
        $visibleSources = $this->sources->visibleTo($actor, function (array $ids) use ($actor) {
            self::$depth++;

            try {
                return Discussion::query()
                    ->whereIn('discussions.id', $ids)
                    ->whereVisibleTo($actor)
                    ->pluck('discussions.id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            } finally {
                self::$depth--;
            }
        });

        $query->where(function (Builder $query) use ($actor, $visibleSources) {
            $query->whereNull('discussions.side_thread_user_id');

            if ($visibleSources) {
                $query->orWhereIn('discussions.side_thread_source_id', $visibleSources);
            }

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
