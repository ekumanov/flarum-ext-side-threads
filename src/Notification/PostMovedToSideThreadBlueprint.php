<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Notification;

use Flarum\Database\AbstractModel;
use Flarum\Discussion\Discussion;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\User\User;

/**
 * "Your post in <source> was moved to a side thread." To the author of a post
 * a moderator moved, about the side thread it now lives in. From nobody: it
 * says what happened, not which moderator did it.
 *
 * The data carries the moved post ids. NotificationSyncer treats notifications
 * with the same type, subject and data as one, and would take an earlier one
 * away from whoever isn't in the new recipient list; the ids keep each move's
 * notification its own.
 */
class PostMovedToSideThreadBlueprint implements BlueprintInterface, AlertableInterface
{
    /**
     * @param int[] $postIds
     */
    public function __construct(
        public Discussion $thread,
        public Discussion $source,
        public array $postIds,
        public int $firstNumber
    ) {
    }

    public function getSubject(): ?AbstractModel
    {
        return $this->thread;
    }

    public function getFromUser(): ?User
    {
        return null;
    }

    public function getData(): mixed
    {
        return [
            'sourceTitle' => $this->source->title,
            'count' => count($this->postIds),
            'number' => $this->firstNumber,
            'postIds' => $this->postIds,
        ];
    }

    public static function getType(): string
    {
        return 'postMovedToSideThread';
    }

    public static function getSubjectModel(): string
    {
        return Discussion::class;
    }
}
