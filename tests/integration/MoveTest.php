<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Tests\integration;

use Carbon\Carbon;
use Psr\Http\Message\ResponseInterface;

/**
 * Moderators moving existing posts into a side thread, and back.
 *
 * Discussion 6, bob's, in General (alice is not side-threaded globally):
 *   #1 post 10  bob    opening post
 *   #2 post 11  alice
 *   #3 post 12  bob    replies to alice's #2 (a post mention)
 *   #4 post 13  mod
 *   #5 post 14  alice
 */
class MoveTest extends SideThreadsTestCase
{
    private const D = 6;

    protected function setUp(): void
    {
        parent::setUp();

        // Replies are found through post mentions.
        $this->extension('flarum-mentions');

        $t = Carbon::parse('2026-02-01 10:00:00');
        $db = $this->database();

        $db->table('discussions')->insert([
            'id' => self::D, 'title' => 'A busy one', 'slug' => 'a-busy-one', 'user_id' => self::BOB,
            'last_post_number' => 5, 'comment_count' => 5, 'participant_count' => 3, 'created_at' => $t, 'last_posted_at' => $t->copy()->addMinutes(4),
            'last_posted_user_id' => self::ALICE, 'is_private' => 0,
        ]);
        $db->table('discussion_tag')->insert(['discussion_id' => self::D, 'tag_id' => 1]);

        $rows = [
            [10, 1, self::BOB, '<t><p>Opening</p></t>'],
            [11, 2, self::ALICE, '<t><p>Alice says something</p></t>'],
            [12, 3, self::BOB, '<r><p><POSTMENTION discussionid="6" displayname="alice" id="11" number="2">@"alice"#p11</POSTMENTION> no</p></r>'],
            [13, 4, self::MOD, '<t><p>Calm down</p></t>'],
            [14, 5, self::ALICE, '<t><p>Alice again</p></t>'],
        ];

        foreach ($rows as $i => [$id, $number, $user, $content]) {
            $db->table('posts')->insert([
                'id' => $id, 'discussion_id' => self::D, 'number' => $number, 'user_id' => $user, 'type' => 'comment',
                'content' => $content, 'created_at' => $t->copy()->addMinutes($i), 'is_private' => 0,
            ]);
        }

        $db->table('discussions')->where('id', self::D)->update(['first_post_id' => 10, 'last_post_id' => 14]);
        $db->table('post_mentions_post')->insert(['post_id' => 12, 'mentions_post_id' => 11]);
    }

    protected function move(int $postId, string|int $target, bool $flag = false, bool $withReplies = false, int $as = self::MOD): ResponseInterface
    {
        return $this->send($this->request('POST', "/api/posts/$postId/side-thread", [
            'authenticatedAs' => $as,
            'json' => ['target' => $target, 'flag' => $flag, 'withReplies' => $withReplies],
        ]));
    }

    protected function moveBack(int $postId, int $as = self::MOD): ResponseInterface
    {
        return $this->send($this->request('DELETE', "/api/posts/$postId/side-thread", ['authenticatedAs' => $as]));
    }

    /**
     * @return array<int, int|string> number => post id, or 'marker'
     */
    protected function stream(int $discussionId): array
    {
        return $this->database()->table('posts')
            ->where('discussion_id', $discussionId)
            ->orderBy('number')
            ->get(['id', 'number', 'type'])
            ->mapWithKeys(fn ($p) => [(int) $p->number => $p->type === 'sideThreadStarted' ? 'marker' : (int) $p->id])
            ->all();
    }

    protected function discussion(int $id): ?object
    {
        return $this->database()->table('discussions')->find($id);
    }

    protected function ok(ResponseInterface $response): array
    {
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->json($response)['meta'];
    }

    public function test_starting_a_side_thread_from_a_post_with_its_replies_and_the_flag(): void
    {
        $meta = $this->ok($this->move(11, 'new', flag: true, withReplies: true));

        $thread = $this->sideThreadOf(self::D, self::ALICE);
        $this->assertNotNull($thread);
        $this->assertSame((int) $thread->id, $meta['threadId']);
        $this->assertTrue($meta['created']);
        $this->assertSame([11, 12], $meta['movedPostIds']);

        // The source keeps its numbers; the marker takes the first gap.
        $this->assertSame([1 => 10, 2 => 'marker', 4 => 13, 5 => 14], $this->stream(self::D));
        $this->assertSame([1 => 11, 2 => 12], $this->stream($thread->id));

        $source = $this->discussion(self::D);
        $this->assertSame(3, (int) $source->comment_count);
        $this->assertSame(14, (int) $source->last_post_id);

        $thread = $this->discussion($thread->id);
        $this->assertSame(11, (int) $thread->first_post_id);
        $this->assertSame(12, (int) $thread->last_post_id);
        $this->assertSame(2, (int) $thread->comment_count);
        $this->assertSame(self::ALICE, (int) $thread->user_id);
        $this->assertSame('2026-02-01 10:01:00', (string) $thread->created_at);
        $this->assertTrue($this->database()->table('discussion_tag')->where('discussion_id', $thread->id)->where('tag_id', self::DESTINATION_TAG)->exists());

        // Flagged: her next reply here follows.
        $this->assertTrue($this->database()->table('side_thread_flags')->where('discussion_id', self::D)->where('user_id', self::ALICE)->exists());
        $response = $this->reply(self::ALICE, self::D, 'And another thing');
        $this->assertSame((string) $thread->id, $this->json($response)['data']['relationships']['discussion']['data']['id']);
        // Others posted after the marker's gap: as for any reply of hers, the
        // marker follows to the end, where readers of the discussion are.
        $this->assertSame([1 => 10, 4 => 13, 5 => 14, 6 => 'marker'], $this->stream(self::D));

        // Both authors are told; the moderator who moved them isn't.
        $notified = $this->database()->table('notifications')->where('type', 'postMovedToSideThread')->pluck('user_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $this->assertSame([self::ALICE, self::BOB], $notified);
        $data = json_decode($this->database()->table('notifications')->where('type', 'postMovedToSideThread')->where('user_id', self::BOB)->value('data'), true);
        $this->assertEquals(['sourceTitle' => 'A busy one', 'count' => 1, 'number' => 2, 'postIds' => [12]], $data);
    }

    public function test_without_the_flag_her_replies_stay_in_the_discussion(): void
    {
        $this->ok($this->move(11, 'new'));

        $this->assertFalse($this->database()->table('side_thread_flags')->exists());
        $this->assertSame((string) self::D, $this->json($this->reply(self::ALICE, self::D))['data']['relationships']['discussion']['data']['id']);
        $this->assertSame([1 => 11], $this->stream($this->sideThreadOf(self::D, self::ALICE)->id), 'replies only on request');
    }

    public function test_later_moves_join_the_side_thread_in_date_order(): void
    {
        $thread = $this->ok($this->move(11, 'new'))['threadId'];

        $meta = $this->ok($this->move(14, $thread));
        $this->assertFalse($meta['created']);
        $this->assertSame([1 => 11, 2 => 14], $this->stream($thread));

        // An older post lands between them: the side thread is renumbered.
        $this->ok($this->move(12, (string) $thread));
        $this->assertSame([1 => 11, 2 => 12, 3 => 14], $this->stream($thread));
        // Moving #5 took the end: the marker followed to the highest gap.
        $this->assertSame([1 => 10, 4 => 13, 5 => 'marker'], $this->stream(self::D));
        $this->assertSame(3, (int) $this->discussion($thread)->comment_count);
        $this->assertSame(2, (int) $this->discussion(self::D)->comment_count, 'source: opening post + mod');
    }

    public function test_an_older_post_by_someone_else_opens_the_side_thread_but_it_stays_hers(): void
    {
        $thread = $this->ok($this->move(14, 'new'))['threadId'];
        $this->ok($this->move(12, $thread));

        $this->assertSame([1 => 12, 2 => 14], $this->stream($thread));
        $row = $this->discussion($thread);
        $this->assertSame(12, (int) $row->first_post_id);
        $this->assertSame(self::ALICE, (int) $row->user_id);
        $this->assertSame(self::ALICE, (int) $row->side_thread_user_id);
    }

    public function test_moving_back_restores_the_exact_place_and_an_emptied_side_thread_goes(): void
    {
        $thread = $this->ok($this->move(11, 'new', withReplies: true))['threadId'];
        $this->assertSame([1 => 10, 2 => 'marker', 4 => 13, 5 => 14], $this->stream(self::D));
        $this->ok($this->move(14, $thread));
        $this->assertSame([1 => 10, 4 => 13, 5 => 'marker'], $this->stream(self::D));

        $meta = $this->ok($this->moveBack(11));
        $this->assertSame(['discussionId' => self::D, 'number' => 2, 'threadDeleted' => false], $meta);
        $this->assertSame([1 => 10, 2 => 11, 4 => 13, 5 => 'marker'], $this->stream(self::D));
        $this->assertSame(12, (int) $this->discussion($thread)->first_post_id);

        // Post 14's place holds the marker: the marker moves to the next gap.
        $this->ok($this->moveBack(14));
        $this->assertSame([1 => 10, 2 => 11, 3 => 'marker', 4 => 13, 5 => 14], $this->stream(self::D));

        $meta = $this->ok($this->moveBack(12));
        $this->assertTrue($meta['threadDeleted']);
        $this->assertSame([1 => 10, 2 => 11, 3 => 12, 4 => 13, 5 => 14], $this->stream(self::D));
        $this->assertNull($this->discussion($thread));
        $this->assertFalse($this->database()->table('side_thread_moves')->exists());

        $source = $this->discussion(self::D);
        $this->assertSame(5, (int) $source->comment_count);
        $this->assertSame(14, (int) $source->last_post_id);
    }

    /**
     * @return array<int, int|null> notification id => the number it opens
     */
    private function moveNotificationNumbers(int $thread): array
    {
        return $this->database()->table('notifications')
            ->where('type', 'postMovedToSideThread')->where('subject_id', $thread)->orderBy('id')
            ->pluck('data', 'id')
            ->map(fn ($data) => json_decode($data, true)['number'] ?? null)
            ->all();
    }

    public function test_a_move_notification_keeps_opening_its_own_post(): void
    {
        $thread = $this->ok($this->move(14, 'new'))['threadId'];
        $this->assertSame([1], array_values($this->moveNotificationNumbers($thread)));

        // An older post of hers arrives: renumbering gives #1 to post 11, so
        // the first notification must now open #2, where post 14 went.
        $this->ok($this->move(11, $thread));
        $this->assertSame([1 => 11, 2 => 14], $this->stream($thread));
        $this->assertSame([2, 1], array_values($this->moveNotificationNumbers($thread)));

        // Post 11 goes back: its notification falls back to the thread start
        // rather than whatever post takes #1 next.
        $this->ok($this->moveBack(11));
        $this->assertSame([2, null], array_values($this->moveNotificationNumbers($thread)));
    }

    public function test_deleting_the_member_keeps_the_side_thread_and_everyone_elses_posts(): void
    {
        // Alice's thread holds her post and Bob's reply to it.
        $thread = $this->ok($this->move(11, 'new', withReplies: true))['threadId'];
        $this->assertSame([1 => 11, 2 => 12], $this->stream($thread));

        $response = $this->send($this->request('DELETE', '/api/users/'.self::ALICE, ['authenticatedAs' => 1]));
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());

        // Core keeps a deleted member's posts (author set to null); her side
        // thread, and Bob's reply in it, must survive too.
        $row = $this->discussion($thread);
        $this->assertNotNull($row, 'the side thread survives its member');
        $this->assertSame([1 => 11, 2 => 12], $this->stream($thread));
        $this->assertSame(self::ALICE, (int) $row->side_thread_user_id, 'still marked as a side thread');
        $this->assertSame(2, $this->database()->table('side_thread_moves')->count());

        // Moderators still see the source, its overview and the thread.
        $this->assertSame(200, $this->get('/api/discussions/'.self::D, self::MOD)->getStatusCode());
        $this->assertSame(200, $this->get('/api/discussions/'.$thread, self::MOD)->getStatusCode());
        $this->assertSame(200, $this->get('/api/discussions/'.$thread, self::BOB)->getStatusCode());

        // And can still move the posts back, marker and all.
        $this->ok($this->moveBack(12));
        $meta = $this->ok($this->moveBack(11));
        $this->assertTrue($meta['threadDeleted']);
        $this->assertSame([1 => 10, 2 => 11, 3 => 12, 4 => 13, 5 => 14], $this->stream(self::D));
        $this->assertNull($this->database()->table('posts')->find(11)->user_id);
    }

    public function test_moving_the_end_keeps_its_numbers_for_moving_back(): void
    {
        // #4 and #5 leave: the marker takes #5, so the next reply gets #6
        // and #4 stays free.
        $thread = $this->ok($this->move(13, 'new'))['threadId'];
        $this->ok($this->move(14, $thread));
        $this->assertSame([1 => 10, 2 => 11, 3 => 12, 5 => 'marker'], $this->stream(self::D));

        $this->assertSame(201, $this->reply(self::BOB, self::D, 'Next')->getStatusCode());
        $next = (int) $this->database()->table('posts')->where('discussion_id', self::D)->where('number', 6)->value('id');
        $this->assertGreaterThan(14, $next);

        $this->assertSame(4, $this->ok($this->moveBack(13))['number']);
        $this->assertSame(5, $this->ok($this->moveBack(14))['number']);
        $this->assertSame([1 => 10, 2 => 11, 3 => 12, 4 => 13, 5 => 14, 6 => $next], $this->stream(self::D));
    }

    public function test_a_post_whose_number_was_taken_comes_back_at_the_end(): void
    {
        $this->ok($this->move(11, 'new', withReplies: true));
        $this->assertSame([1 => 10, 2 => 'marker', 4 => 13, 5 => 14], $this->stream(self::D));

        // Something outside this extension filled the gap (say, a merge).
        $this->database()->table('posts')->insert([
            'id' => 20, 'discussion_id' => self::D, 'number' => 3, 'user_id' => self::BOB, 'type' => 'comment',
            'content' => '<t><p>Filler</p></t>', 'created_at' => Carbon::parse('2026-02-01 10:02:30'), 'is_private' => 0,
        ]);

        $this->assertSame(6, $this->ok($this->moveBack(12))['number']);
        $this->assertSame([1 => 10, 2 => 'marker', 3 => 20, 4 => 13, 5 => 14, 6 => 12], $this->stream(self::D));
    }

    public function test_only_moderators_move_and_only_what_may_move(): void
    {
        // No permission.
        $this->assertSame(403, $this->move(11, 'new', as: self::BOB)->getStatusCode());
        // The opening post.
        $this->assertSame(422, $this->move(10, 'new')->getStatusCode());
        // A side thread for the discussion's own author.
        $this->assertSame(422, $this->move(12, 'new')->getStatusCode());
        // A private discussion the moderator can't even see.
        $this->assertSame(404, $this->move(4, 'new')->getStatusCode());
        // A side thread of another discussion.
        $other = $this->makeSideThread(self::PASH, 1);
        $this->assertSame(422, $this->move(11, $other->id)->getStatusCode());
        // Bad input.
        $this->assertSame(422, $this->move(11, 'sideways')->getStatusCode());
        // A post that wasn't moved can't move back.
        $this->assertSame(422, $this->moveBack(13)->getStatusCode());
        $this->assertSame(403, $this->moveBack(13, self::BOB)->getStatusCode());

        $this->assertSame([1 => 10, 2 => 11, 3 => 12, 4 => 13, 5 => 14], $this->stream(self::D), 'nothing moved');
    }

    public function test_no_post_moves_where_its_author_could_no_longer_see_it(): void
    {
        // pash is side-threaded globally and alice ignores him: his side
        // thread is invisible to her.
        $this->assertSame(201, $this->reply(self::PASH, self::D, 'Pash chimes in')->getStatusCode());
        $pashThread = $this->sideThreadOf(self::D, self::PASH);

        $response = $this->move(11, $pashThread->id);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('ignores', (string) $response->getBody());

        // Bob's reply to her goes along with his own post; hers stays.
        $this->database()->table('post_mentions_post')->insert(['post_id' => 14, 'mentions_post_id' => 12]);
        $meta = $this->ok($this->move(12, $pashThread->id, withReplies: true));
        $this->assertSame([12], $meta['movedPostIds']);
    }

    public function test_a_global_member_is_never_flagged_per_discussion(): void
    {
        $this->assertSame(201, $this->reply(self::PASH, 5, 'Pash again')->getStatusCode());
        // His old post 6 in discussion 5 joins the side thread his reply opened.
        $this->ok($this->move(6, 'new', flag: true));

        $thread = $this->sideThreadOf(5, self::PASH);
        $this->assertSame(6, (int) $this->database()->table('posts')->where('discussion_id', $thread->id)->where('number', 1)->value('id'));
        $this->assertFalse($this->database()->table('side_thread_flags')->exists());
    }

    public function test_mentions_follow_the_moved_post(): void
    {
        $thread = $this->ok($this->move(11, 'new'))['threadId'];

        // Bob's #3 mentions alice's post, now #1 of the side thread.
        $html = $this->json($this->get('/api/posts/12', self::BOB))['data']['attributes']['contentHtml'];
        $this->assertMatchesRegularExpression('~/d/'.$thread.'[^"/]*/1"~', $html);
    }

    public function test_moderators_see_the_overview_and_which_posts_can_go_back(): void
    {
        $thread = $this->ok($this->move(11, 'new', flag: true))['threadId'];

        $attributes = $this->json($this->get('/api/discussions/'.self::D, self::MOD))['data']['attributes'];
        $this->assertSame([
            'flagged' => [['id' => self::ALICE, 'name' => 'alice']],
            'threads' => [['id' => $thread, 'userId' => self::ALICE, 'name' => 'alice', 'global' => false, 'comments' => 1]],
        ], $attributes['sideThreadOverview']);
        $this->assertArrayNotHasKey('sideThreadOverview', $this->json($this->get('/api/discussions/'.self::D, self::BOB))['data']['attributes']);

        $this->assertTrue($this->json($this->get('/api/posts/11', self::MOD))['data']['attributes']['canMoveBackFromSideThread']);
        $this->assertFalse($this->json($this->get('/api/posts/13', self::MOD))['data']['attributes']['canMoveBackFromSideThread']);
        $this->assertArrayNotHasKey('canMoveBackFromSideThread', $this->json($this->get('/api/posts/11', self::BOB))['data']['attributes']);
    }

    public function test_deleting_a_moved_post_forgets_its_move(): void
    {
        $this->ok($this->move(11, 'new', withReplies: true));

        $this->assertSame(204, $this->send($this->request('DELETE', '/api/posts/12', ['authenticatedAs' => 1]))->getStatusCode());
        $this->assertSame([11], $this->database()->table('side_thread_moves')->pluck('post_id')->map(fn ($id) => (int) $id)->all());
    }
}
