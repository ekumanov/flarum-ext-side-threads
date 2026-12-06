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
        $showingToMember = fn (Discussion $discussion, Context $context) => $context->showing(DiscussionResource::class)
            && SideThreads::isSideThreaded($context->getActor());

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

            // For the side-threaded member himself, on a discussion page: does
            // a reply here go to his side thread, and does that exist yet?
            Schema\Boolean::make('repliesGoToSideThread')
                ->visible($showingToMember)
                ->get(fn (Discussion $discussion, Context $context) => $this->sideThreads->routes($context->getActor(), $discussion)),

            Schema\Integer::make('mySideThreadId')
                ->nullable()
                ->visible($showingToMember)
                ->get(function (Discussion $discussion, Context $context) {
                    if (! $this->sideThreads->routes($context->getActor(), $discussion)) {
                        return null;
                    }

                    $thread = $this->sideThreads->find($discussion, $context->getActor());

                    return $thread && $thread->first_post_id !== null ? (int) $thread->id : null;
                }),
        ];
    }
}
