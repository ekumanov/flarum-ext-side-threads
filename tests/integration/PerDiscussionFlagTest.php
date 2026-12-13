<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Tests\integration;

use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Psr\Http\Message\ResponseInterface;

/**
 * A member flagged in one discussion only: alice (not side-threaded globally)
 * is flagged in bob's discussion 1 and replies normally everywhere else.
 */
class PerDiscussionFlagTest extends SideThreadsTestCase
{
    protected function flag(int $as, int $discussionId, mixed $userId, mixed $flagged = true): ResponseInterface
    {
        return $this->send($this->request('POST', "/api/discussions/$discussionId/side-thread-flags", [
            'authenticatedAs' => $as,
            'json' => ['userId' => $userId, 'flagged' => $flagged],
        ]));
    }

    protected function flaggedRows(): array
    {
        return $this->database()->table('side_thread_flags')
            ->orderBy('discussion_id')->orderBy('user_id')
            ->get(['discussion_id', 'user_id', 'flagged_by'])
            ->map(fn ($r) => [(int) $r->discussion_id, (int) $r->user_id, $r->flagged_by === null ? null : (int) $r->flagged_by])
            ->all();
    }

    protected function discussionAttributes(int $id, int $as): array
    {
        $response = $this->get("/api/discussions/$id", $as);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->json($response)['data']['attributes'];
    }

    public function test_a_moderator_flags_a_member_in_one_discussion(): void
    {
        $response = $this->flag(self::MOD, 1, self::ALICE);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([self::ALICE], $this->json($response)['meta']['sideThreadFlaggedUserIds']);
        $this->assertSame([[1, self::ALICE, self::MOD]], $this->flaggedRows());

        // Flagging twice is harmless.
        $this->assertSame(200, $this->flag(self::MOD, 1, (string) self::ALICE)->getStatusCode());
        $this->assertCount(1, $this->flaggedRows());
    }

    public function test_her_replies_in_that_discussion_go_to_a_side_thread_and_nowhere_else(): void
    {
        $this->flag(self::MOD, 1, self::ALICE);

        $response = $this->reply(self::ALICE, 1, 'Flagged here');
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $thread = $this->sideThreadOf(1, self::ALICE);
        $this->assertNotNull($thread);
        $this->assertSame((string) $thread->id, $this->json($response)['data']['relationships']['discussion']['data']['id']);
        $this->assertSame(1, (int) $this->database()->table('discussions')->where('id', 1)->value('comment_count'), 'source not bumped');
        $this->assertSame(1, $this->database()->table('posts')->where('discussion_id', 1)->where('type', 'sideThreadStarted')->where('user_id', self::ALICE)->count(), 'one marker');

        // A second reply joins the same side thread.
        $this->assertSame(201, $this->reply(self::ALICE, 1, 'Again')->getStatusCode());
        $this->assertSame(2, (int) $this->database()->table('discussions')->where('id', $thread->id)->value('comment_count'));

        // In discussion 5 she isn't flagged: a normal reply.
        $response = $this->reply(self::ALICE, 5, 'Normal here');
        $this->assertSame('5', $this->json($response)['data']['relationships']['discussion']['data']['id']);
        $this->assertNull($this->sideThreadOf(5, self::ALICE));
    }

    public function test_unflagging_stops_routing_and_keeps_the_side_thread(): void
    {
        $this->flag(self::MOD, 1, self::ALICE);
        $thread = $this->makeSideThread(self::ALICE, 1);

        $response = $this->flag(self::MOD, 1, self::ALICE, false);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([], $this->json($response)['meta']['sideThreadFlaggedUserIds']);
        $this->assertSame([], $this->flaggedRows());

        $response = $this->reply(self::ALICE, 1, 'Back in the source');
        $this->assertSame('1', $this->json($response)['data']['relationships']['discussion']['data']['id']);

        $this->assertNotNull($this->database()->table('discussions')->find($thread->id), 'side thread stays');
        $this->assertSame(1, $this->database()->table('posts')->where('discussion_id', 1)->where('type', 'sideThreadStarted')->count(), 'marker stays');
    }

    public function test_global_flag_routes_everywhere_and_a_per_discussion_flag_is_refused_for_him(): void
    {
        // pash is globally side-threaded: a per-discussion row would be inert.
        $response = $this->flag(self::MOD, 1, self::PASH);
        $this->assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([], $this->flaggedRows());

        $this->assertSame(201, $this->reply(self::PASH, 5, 'Routed by the global flag')->getStatusCode());
        $this->assertNotNull($this->sideThreadOf(5, self::PASH));
    }

    public function test_a_leftover_row_for_a_globally_flagged_member_changes_nothing(): void
    {
        // Flagged here first, then globally: both on, one side thread.
        $this->flag(self::MOD, 1, self::ALICE);
        User::query()->where('id', self::ALICE)->update(['side_threaded_at' => '2026-01-02 10:00:00']);

        $this->assertSame(201, $this->reply(self::ALICE, 1, 'Both flags')->getStatusCode());
        $this->assertSame(1, $this->database()->table('discussions')->where('side_thread_source_id', 1)->where('side_thread_user_id', self::ALICE)->count());

        // Global off again: only the per-discussion flag is left, discussion 5 is normal.
        User::query()->where('id', self::ALICE)->update(['side_threaded_at' => null]);
        $this->assertSame('5', $this->json($this->reply(self::ALICE, 5, 'Normal'))['data']['relationships']['discussion']['data']['id']);
        $this->assertSame(201, $this->reply(self::ALICE, 1, 'Still routed here')->getStatusCode());
        $this->assertSame(2, (int) $this->database()->table('discussions')->where('id', $this->sideThreadOf(1, self::ALICE)->id)->value('comment_count'));
    }

    public function test_where_a_flag_is_refused(): void
    {
        // Bob in his own discussion.
        $this->assertSame(422, $this->flag(self::MOD, 1, self::BOB)->getStatusCode());
        // A private discussion (the moderator can't even see it).
        $this->assertContains($this->flag(1, 4, self::ALICE)->getStatusCode(), [404, 422]);
        // Inside a side thread.
        $thread = $this->makeSideThread(self::PASH, 1);
        $this->assertSame(422, $this->flag(self::MOD, (int) $thread->id, self::ALICE)->getStatusCode());
        // Oneself.
        $this->assertSame(422, $this->flag(self::MOD, 1, self::MOD)->getStatusCode());
        // Bad input.
        $this->assertSame(422, $this->flag(self::MOD, 1, 999)->getStatusCode());
        $this->assertSame(422, $this->flag(self::MOD, 1, 'alice')->getStatusCode());
        $this->assertSame(422, $this->flag(self::MOD, 1, self::ALICE, 'yes')->getStatusCode());

        $this->assertSame([], $this->flaggedRows());
    }

    public function test_no_flag_without_a_destination_tag(): void
    {
        $this->setting('ekumanov-side-threads.tag_id', '');

        $this->assertSame(422, $this->flag(self::MOD, 1, self::ALICE)->getStatusCode());
    }

    public function test_members_without_the_permission_cannot_flag_or_unflag(): void
    {
        $this->assertSame(403, $this->flag(self::BOB, 1, self::ALICE)->getStatusCode());
        $this->assertSame(403, $this->flag(self::ALICE, 1, self::CARL)->getStatusCode());

        $this->flag(self::MOD, 1, self::ALICE);
        $this->assertSame(403, $this->flag(self::ALICE, 1, self::ALICE, false)->getStatusCode(), 'she cannot unflag herself');
        $this->assertCount(1, $this->flaggedRows());

        // Guests are turned away (CSRF or authentication) before anything else.
        $response = $this->send($this->request('POST', '/api/discussions/1/side-thread-flags', [
            'json' => ['userId' => self::ALICE, 'flagged' => false],
        ]));
        $this->assertContains($response->getStatusCode(), [400, 401]);
        $this->assertCount(1, $this->flaggedRows());
    }

    public function test_the_member_learns_where_her_replies_go_and_nobody_else_learns_her_flag(): void
    {
        $this->flag(self::MOD, 1, self::ALICE);

        $this->assertTrue($this->discussionAttributes(1, self::ALICE)['repliesGoToSideThread']);
        $this->assertFalse($this->discussionAttributes(5, self::ALICE)['repliesGoToSideThread']);
        $this->assertArrayNotHasKey('sideThreadOverview', $this->discussionAttributes(1, self::ALICE));

        // Bob sees false for his own replies, and not who is flagged.
        $bob = $this->discussionAttributes(1, self::BOB);
        $this->assertFalse($bob['repliesGoToSideThread']);
        $this->assertArrayNotHasKey('sideThreadOverview', $bob);

        // Guests get nothing.
        $guest = $this->json($this->get('/api/discussions/1'))['data']['attributes'];
        $this->assertArrayNotHasKey('repliesGoToSideThread', $guest);

        // Moderators see the list; where flags can't apply it is null.
        $this->assertSame([['id' => self::ALICE, 'name' => 'alice']], $this->discussionAttributes(1, self::MOD)['sideThreadOverview']['flagged']);
        $thread = $this->makeSideThread(self::PASH, 5);
        $inThread = $this->discussionAttributes((int) $thread->id, self::MOD);
        $this->assertArrayHasKey('sideThreadOverview', $inThread);
        $this->assertNull($inThread['sideThreadOverview']);

        // Unflagged: the field is still sent, now false, so her browser drops the stale true.
        $this->flag(self::MOD, 1, self::ALICE, false);
        $this->assertFalse($this->discussionAttributes(1, self::ALICE)['repliesGoToSideThread']);
    }

    public function test_her_ignorers_keep_the_ordinary_collapse_not_the_hard_hide(): void
    {
        $this->prepareDatabase([
            'ignored_user' => [
                ['user_id' => self::BOB, 'ignored_user_id' => self::ALICE, 'ignored_at' => '2026-01-01 10:00:00'],
            ],
        ]);

        $this->flag(self::MOD, 1, self::ALICE);
        $thread = $this->makeSideThread(self::ALICE, 1);
        $this->assertSame(201, $this->reply(self::ALICE, 5, 'Elsewhere')->getStatusCode());

        // Bob ignores her, but she is not globally flagged: the server hides nothing.
        $this->assertSame(200, $this->get("/api/discussions/{$thread->id}", self::BOB)->getStatusCode());
        $posts = $this->json($this->get('/api/posts?filter[discussion]=5', self::BOB))['data'];
        $this->assertContains(self::ALICE, array_map(fn ($p) => (int) $p['relationships']['user']['data']['id'], $posts));
    }

    public function test_flags_go_with_their_discussion_member_and_moderator(): void
    {
        $this->flag(self::MOD, 1, self::ALICE);
        $this->flag(self::MOD, 5, self::ALICE);
        $this->flag(1, 1, self::MOD); // by the admin

        $this->assertSame([[1, self::ALICE, self::MOD], [1, self::MOD, 1], [5, self::ALICE, self::MOD]], $this->flaggedRows());

        // The flagging moderator leaves: the flags stay, unattributed.
        User::query()->findOrFail(self::MOD)->delete();
        $this->assertSame([[1, self::ALICE, null], [5, self::ALICE, null]], $this->flaggedRows());

        // The discussion goes: its flags go.
        Discussion::query()->findOrFail(5)->delete();
        $this->assertSame([[1, self::ALICE, null]], $this->flaggedRows());

        // The member goes: hers go.
        User::query()->findOrFail(self::ALICE)->delete();
        $this->assertSame([], $this->flaggedRows());
    }
}
