<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Access;

use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Posts by a side-threaded member the actor ignores are not visible to the
 * actor: his earlier replies in other people's discussions, and the side
 * thread markers. Applies on the per-discussion fast path too: core calls
 * scopers that don't opt into it in the ordinary way.
 */
class ScopePostVisibility
{
    public function __construct(
        protected HiddenAuthors $hiddenAuthors
    ) {
    }

    public function __invoke(User $actor, Builder $query): void
    {
        if ($hidden = $this->hiddenAuthors->for($actor)) {
            // NOT IN alone drops rows whose author was deleted (NULL).
            $query->where(fn ($q) => $q->whereNull('posts.user_id')->orWhereNotIn('posts.user_id', $hidden));
        }
    }
}
