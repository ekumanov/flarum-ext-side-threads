<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Tests\integration;

use Ekumanov\SideThreads\Notification\DropForIgnorers;
use Flarum\Database\AbstractModel;
use Flarum\Discussion\Discussion;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Post\Post;
use Flarum\User\User;

class NotificationTest extends SideThreadsTestCase
{
    private function blueprint(?User $from, ?AbstractModel $subject): BlueprintInterface
    {
        return new class($from, $subject) implements BlueprintInterface {
            public function __construct(private ?User $from, private ?AbstractModel $subject)
            {
            }

            public function getFromUser(): ?User
            {
                return $this->from;
            }

            public function getSubject(): ?AbstractModel
            {
                return $this->subject;
            }

            public function getData(): mixed
            {
                return null;
            }

            public static function getType(): string
            {
                return 'test';
            }

            public static function getSubjectModel(): string
            {
                return Post::class;
            }
        };
    }

    private function recipientIds(BlueprintInterface $blueprint): array
    {
        $recipients = User::query()->whereIn('id', [self::ALICE, self::BOB])->orderBy('id')->get()->all();

        return array_map(fn (User $user) => $user->id, resolve(DropForIgnorers::class)($blueprint, $recipients));
    }

    public function test_notifications_from_him_skip_his_ignorers(): void
    {
        $this->app();

        $this->assertSame([self::BOB], $this->recipientIds($this->blueprint(User::find(self::PASH), Post::find(1))));
    }

    public function test_notifications_about_his_side_thread_skip_his_ignorers(): void
    {
        $thread = $this->makeSideThread();
        $post = Post::query()->where('discussion_id', $thread->id)->first();

        // From bob, but about something in pash's side thread.
        $this->assertSame([self::BOB], $this->recipientIds($this->blueprint(User::find(self::BOB), $post)));
        $this->assertSame([self::BOB], $this->recipientIds($this->blueprint(User::find(self::BOB), Discussion::find($thread->id))));
    }

    public function test_other_notifications_are_untouched(): void
    {
        $this->app();

        $this->assertSame([self::ALICE, self::BOB], $this->recipientIds($this->blueprint(User::find(self::BOB), Post::find(1))));
        $this->assertSame([self::ALICE, self::BOB], $this->recipientIds($this->blueprint(null, null)));
    }
}
