<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Api;

use Ekumanov\SideThreads\SideThreadMover;
use Ekumanov\SideThreads\SideThreads;
use Flarum\Api\Context;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Foundation\ValidationException;
use Flarum\Post\Post;
use Flarum\User\Exception\PermissionDeniedException;
use Illuminate\Support\Arr;

/**
 * POST /api/posts/{id}/side-thread  {"target": "new"|<side thread id>, "flag": bool, "withReplies": bool}
 *   Moves the post (and, with withReplies, the posts in its discussion that
 *   mention it) into a side thread of its discussion. "new" is the side
 *   thread of the post's author, started if he has none here yet; flag also
 *   sends that side thread's member's future replies in this discussion there.
 *
 * DELETE /api/posts/{id}/side-thread
 *   Puts a moved post back where it was.
 *
 * The post is found through the actor's visibility scope.
 */
class MoveToSideThreadEndpoint
{
    public static function move(): Endpoint
    {
        return Endpoint::make('sideThread.move')
            ->route('POST', '/{id}/side-thread')
            ->authenticated()
            ->action(fn (Context $context) => resolve(self::class)->handleMove($context));
    }

    public static function moveBack(): Endpoint
    {
        return Endpoint::make('sideThread.moveBack')
            ->route('DELETE', '/{id}/side-thread')
            ->authenticated()
            ->action(fn (Context $context) => resolve(self::class)->handleMoveBack($context));
    }

    public function __construct(
        protected SideThreadMover $mover
    ) {
    }

    public function handleMove(Context $context): array
    {
        $actor = $context->getActor();
        /** @var Post $post */
        $post = $context->model;

        if (! $actor->hasPermission(SideThreads::PERMISSION)) {
            throw new PermissionDeniedException();
        }

        $body = $context->body() ?? [];
        $target = Arr::get($body, 'target');
        $flag = Arr::get($body, 'flag', false);
        $withReplies = Arr::get($body, 'withReplies', false);

        if (! (is_int($target) || (is_string($target) && ($target === 'new' || ctype_digit($target))))) {
            throw new ValidationException(['target' => 'target must be "new" or a side thread id.']);
        }

        if (! is_bool($flag) || ! is_bool($withReplies)) {
            throw new ValidationException(['flag' => 'flag and withReplies must be true or false.']);
        }

        $result = $this->mover->move($post, $target === 'new' ? 'new' : (int) $target, $flag, $withReplies, $actor);

        return [
            'meta' => [
                'threadId' => (int) $result['thread']->id,
                'created' => $result['created'],
                'movedPostIds' => $result['posts']->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                'firstNumber' => (int) $result['posts']->min('number'),
            ],
        ];
    }

    public function handleMoveBack(Context $context): array
    {
        $actor = $context->getActor();
        /** @var Post $post */
        $post = $context->model;

        if (! $actor->hasPermission(SideThreads::PERMISSION)) {
            throw new PermissionDeniedException();
        }

        $result = $this->mover->moveBack($post, $actor);

        return [
            'meta' => [
                'discussionId' => (int) $result['source']->id,
                'number' => $result['number'],
                'threadDeleted' => $result['threadDeleted'],
            ],
        ];
    }
}
