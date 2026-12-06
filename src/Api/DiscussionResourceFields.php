<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Api;

use Ekumanov\SideThreads\SideThreads;
use Flarum\Api\Context;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;

class DiscussionResourceFields
{
    public function __construct(
        protected SideThreads $sideThreads
    ) {
    }

    public function __invoke(): array
    {
        // Sent to every signed-in member on a discussion page, true or false:
        // it only ever describes the actor's own replies, so it reveals nobody
        // else's flag. Sending false too matters: with the field left out, an
        // unflagged member's browser would keep the stale `true` it had.
        $onDiscussionPage = fn (Discussion $discussion, Context $context) => $context->showing(DiscussionResource::class)
            && ! $context->getActor()->isGuest();

        return [
            Schema\Boolean::make('isSideThread')
                ->get(fn (Discussion $discussion) => SideThreads::isSideThread($discussion)),

            // Only what the actor may see: a side thread is only visible with
            // its source anyway, but never hand out a discussion unchecked.
            Schema\Relationship\ToOne::make('sideThreadSource')
                ->type('discussions')
                ->includable()
                ->get(function (Discussion $discussion, Context $context) {
                    if ($discussion->side_thread_source_id === null) {
                        return null;
                    }

                    return Discussion::query()
                        ->whereVisibleTo($context->getActor())
                        ->find($discussion->side_thread_source_id);
                }),

            // Does the actor's reply here go to his side thread (global or
            // per-discussion flag)? Drives the composer notice, the redirect
            // after posting and the typing guard.
            Schema\Boolean::make('repliesGoToSideThread')
                ->visible($onDiscussionPage)
                ->get(fn (Discussion $discussion, Context $context) => $this->sideThreads->routes($context->getActor(), $discussion)),

            Schema\Integer::make('mySideThreadId')
                ->nullable()
                ->visible($onDiscussionPage)
                ->get(function (Discussion $discussion, Context $context) {
                    if (! $this->sideThreads->routes($context->getActor(), $discussion)) {
                        return null;
                    }

                    $thread = $this->sideThreads->find($discussion, $context->getActor());

                    return $thread && $thread->first_post_id !== null ? (int) $thread->id : null;
                }),

            // For moderators on a discussion page: who is flagged in this
            // discussion only. Null where per-discussion flags don't apply
            // (private, a side thread, no destination tag), which also hides
            // the post menu item.
            Schema\Arr::make('sideThreadFlaggedUserIds')
                ->nullable()
                ->visible(fn (Discussion $discussion, Context $context) => $context->showing(DiscussionResource::class)
                    && $context->getActor()->hasPermission(SideThreads::PERMISSION))
                ->get(fn (Discussion $discussion) => $this->sideThreads->takesSideThreads($discussion)
                    ? $this->sideThreads->flaggedUserIds($discussion)
                    : null),
        ];
    }
}
