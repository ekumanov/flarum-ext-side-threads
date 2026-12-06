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
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Tobyz\JsonApiServer\Schema\Field\Field;

/**
 * Sends a side-threaded member's reply to his side thread of the discussion it
 * was written in.
 *
 * This is the setter of PostResource's `discussion` relationship, not a
 * Post\Event\Saving listener, on purpose. In the create endpoint the order is:
 * visible() (view + reply permission, checked against the discussion he
 * replied to) → validation → setValues (here) → Saving event → save. Saving
 * listeners such as flarum/approval read $post->discussion, and Laravel gives
 * listeners no priority, so swapping in a listener would race them. Here every
 * one of them already sees the side thread. It is also before the INSERT, which
 * matters: Post::boot numbers the post from the discussion_id it has then.
 */
class RouteReplyToSideThread
{
    public function __construct(
        protected SideThreads $sideThreads
    ) {
    }

    public function __invoke(Field $field): Field
    {
        return $field->set(function (Post $post, ?Discussion $discussion, Context $context) {
            if (
                $discussion
                && ! $context->internal('isFirstPost')
                && $this->sideThreads->routes($context->getActor(), $discussion)
            ) {
                $discussion = $this->sideThreads->findOrCreate($discussion, $context->getActor());
            }

            $post->discussion()->associate($discussion);
        });
    }
}
