<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Tests\integration;

use Ekumanov\SideThreads\Console\SweepCommand;
use Flarum\Discussion\Discussion;
use Symfony\Component\Console\Tester\CommandTester;

class ApprovalAndSweepTest extends SideThreadsTestCase
{
    public function test_an_unapproved_reply_holds_back_the_side_thread_not_the_source(): void
    {
        $this->extension('flarum-flags', 'flarum-approval');
        $this->app();

        // Members post without approval by default; take that away.
        $this->database()->table('group_permission')
            ->whereIn('permission', ['discussion.startWithoutApproval', 'discussion.replyWithoutApproval'])
            ->delete();

        $response = $this->reply(self::PASH, 1, 'Needs a look');
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $thread = $this->sideThreadOf(1, self::PASH);
        $this->assertSame(0, (int) $thread->is_approved);
        $this->assertSame(1, (int) $this->database()->table('discussions')->where('id', 1)->value('is_approved'));
        $this->assertSame(0, (int) $this->database()->table('posts')->where('discussion_id', $thread->id)->value('is_approved'));

        // Bob can't see a side thread that waits for approval.
        $this->assertSame(404, $this->get("/api/discussions/$thread->id", self::BOB)->getStatusCode());
    }

    public function test_the_sweep_removes_only_old_empty_side_threads(): void
    {
        $this->prepareDatabase([
            Discussion::class => [
                // Empty and old: a reply that was rejected after the side thread was made.
                ['id' => 60, 'title' => 'Bob asks about pianos', 'user_id' => self::PASH, 'first_post_id' => null, 'comment_count' => 0, 'created_at' => '2026-01-01 10:00:00', 'is_private' => 0, 'side_thread_source_id' => 1, 'side_thread_user_id' => self::PASH],
                // Empty but fresh: its reply may still be on its way.
                ['id' => 61, 'title' => 'Older talk', 'user_id' => self::PASH, 'first_post_id' => null, 'comment_count' => 0, 'created_at' => date('Y-m-d H:i:s'), 'is_private' => 0, 'side_thread_source_id' => 5, 'side_thread_user_id' => self::PASH],
            ],
        ]);

        $this->app();

        $tester = new CommandTester(resolve(SweepCommand::class));
        $tester->execute([]);

        $this->assertNull($this->database()->table('discussions')->find(60));
        $this->assertNotNull($this->database()->table('discussions')->find(61));
        $this->assertNotNull($this->database()->table('discussions')->find(1), 'never a source');
    }
}
