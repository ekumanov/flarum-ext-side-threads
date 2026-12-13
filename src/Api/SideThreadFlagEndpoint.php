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
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Discussion\Discussion;
use Flarum\Foundation\ValidationException;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use Illuminate\Support\Arr;

/**
 * POST /api/discussions/{id}/side-thread-flags  {"userId": 12, "flagged": true}
 *
 * Sends one member's future replies in this discussion only to his side thread
 * of it, or stops doing so. Unflagging only stops the routing: an existing side
 * thread and its marker stay where they are.
 */
class SideThreadFlagEndpoint
{
    public static function make(): Endpoint
    {
        return Endpoint::make('sideThreadFlags.set')
            ->route('POST', '/{id}/side-thread-flags')
            ->authenticated()
            ->action(fn (Context $context) => resolve(self::class)->handle($context));
    }

    public function __construct(
        protected SideThreads $sideThreads
    ) {
    }

    public function handle(Context $context): array
    {
        $actor = $context->getActor();
        /** @var Discussion $discussion found through the actor's visibility scope */
        $discussion = $context->model;

        if (! $actor->hasPermission(SideThreads::PERMISSION)) {
            throw new PermissionDeniedException();
        }

        $body = $context->body() ?? [];
        $userId = Arr::get($body, 'userId');
        $flagged = Arr::get($body, 'flagged');

        if (! is_bool($flagged)) {
            throw new ValidationException(['flagged' => 'flagged must be true or false.']);
        }

        $member = is_int($userId) || (is_string($userId) && ctype_digit($userId))
            ? User::query()->find((int) $userId)
            : null;

        if (! $member) {
            throw new ValidationException(['userId' => 'No such member.']);
        }

        if ($member->is($actor)) {
            throw new ValidationException(['userId' => 'You can\'t flag yourself.']);
        }

        if ($flagged) {
            if (! $this->sideThreads->canBeFlaggedIn($discussion, $member)) {
                throw new ValidationException(['userId' => 'This member\'s replies here can\'t go to a side thread.']);
            }

            $this->sideThreads->flag($discussion, $member, $actor);
        } else {
            $this->sideThreads->unflag($discussion, $member);
        }

        return [
            'meta' => [
                'sideThreadFlaggedUserIds' => $this->sideThreads->flaggedUserIds($discussion),
                'sideThreadOverview' => $this->sideThreads->overview($discussion),
            ],
        ];
    }
}
