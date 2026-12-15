<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Tests\integration;

use Flarum\Discussion\Discussion;
use Flarum\Post\Post;

class VisibilityTest extends SideThreadsTestCase
{
    public function test_an_ignorer_does_not_see_the_side_thread_but_others_do(): void
    {
        $thread = $this->makeSideThread();

        $this->assertSame(404, $this->get("/api/discussions/$thread->id", self::ALICE)->getStatusCode());
        $this->assertSame(200, $this->get("/api/discussions/$thread->id", self::BOB)->getStatusCode());
        $this->assertSame(200, $this->get("/api/discussions/$thread->id")->getStatusCode(), 'guests');
        $this->assertSame(200, $this->get("/api/discussions/$thread->id", self::PASH)->getStatusCode());
    }

    public function test_an_ignorer_does_not_see_the_marker_in_the_source(): void
    {
        $this->makeSideThread();
        $markerId = (string) $this->database()->table('posts')->where('discussion_id', 1)->where('type', 'sideThreadStarted')->value('id');

        $postIds = fn (int $as) => array_column($this->json($this->get('/api/discussions/1', $as))['data']['relationships']['posts']['data'], 'id');

        $this->assertNotContains($markerId, $postIds(self::ALICE));
        $this->assertContains($markerId, $postIds(self::BOB));
    }

    public function test_an_ignorer_does_not_see_his_own_discussions_or_older_posts(): void
    {
        $this->assertSame(404, $this->get('/api/discussions/3', self::ALICE)->getStatusCode());
        $this->assertSame(200, $this->get('/api/discussions/3', self::BOB)->getStatusCode());

        $this->assertSame(404, $this->get('/api/posts/6', self::ALICE)->getStatusCode());
        $this->assertSame(200, $this->get('/api/posts/6', self::BOB)->getStatusCode());

        // The discussion he replied in before is still there, without him.
        $this->assertSame(200, $this->get('/api/discussions/5', self::ALICE)->getStatusCode());
    }

    public function test_an_ignorer_still_sees_posts_and_discussions_of_deleted_members(): void
    {
        $db = $this->database();
        $db->table('discussions')->insert(['id' => 40, 'title' => 'By a deleted member', 'user_id' => null, 'comment_count' => 1, 'last_post_number' => 1, 'created_at' => '2026-01-01 10:00:00', 'is_private' => 0]);
        $db->table('discussion_tag')->insert(['discussion_id' => 40, 'tag_id' => 1]);
        $db->table('posts')->insert([
            ['id' => 41, 'discussion_id' => 40, 'number' => 1, 'user_id' => null, 'type' => 'comment', 'content' => '<t><p>Orphan</p></t>', 'created_at' => '2026-01-01 10:00:00', 'is_private' => 0],
            ['id' => 42, 'discussion_id' => 5, 'number' => 3, 'user_id' => null, 'type' => 'comment', 'content' => '<t><p>Orphan reply</p></t>', 'created_at' => '2026-01-01 11:00:00', 'is_private' => 0],
        ]);
        $db->table('discussions')->where('id', 40)->update(['first_post_id' => 41, 'last_post_id' => 41]);

        // Alice ignores pash: she loses him, not everyone whose account is gone.
        $this->assertSame(200, $this->get('/api/discussions/40', self::ALICE)->getStatusCode());
        $this->assertSame(200, $this->get('/api/posts/41', self::ALICE)->getStatusCode());
        $this->assertSame(200, $this->get('/api/posts/42', self::ALICE)->getStatusCode());
        $this->assertSame(404, $this->get('/api/posts/6', self::ALICE)->getStatusCode());
        $this->assertSame(404, $this->get('/api/discussions/2', self::ALICE)->getStatusCode(), 'restricted stays restricted');
    }

    public function test_the_discussion_list_of_an_ignorer_leaves_him_out(): void
    {
        $thread = $this->makeSideThread();

        $listed = fn (int $as, string $query = '') => array_column($this->json($this->get('/api/discussions'.$query, $as))['data'], 'id');

        $this->assertNotContains('3', $listed(self::ALICE));
        $this->assertContains('3', $listed(self::BOB));

        // The side thread is in a hidden tag: off All Discussions for everyone,
        // on the tag's own page for those who may see it.
        $this->assertNotContains((string) $thread->id, $listed(self::BOB));
        $this->assertContains((string) $thread->id, $listed(self::BOB, '?filter[tag]=side-threads'));
        $this->assertNotContains((string) $thread->id, $listed(self::ALICE, '?filter[tag]=side-threads'));
    }

    public function test_a_side_thread_of_a_restricted_discussion_is_only_visible_to_who_sees_the_source(): void
    {
        // A side thread of the staff-only discussion 2, made directly: pash
        // couldn't reply there himself. (Keyed by model class like the shared
        // fixture: a table-name key would replace those rows, not add to them.)
        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 50, 'title' => 'Staff only', 'user_id' => self::PASH, 'first_post_id' => 51, 'last_post_id' => 51, 'last_post_number' => 1, 'comment_count' => 1, 'created_at' => '2026-01-02 10:00:00', 'last_posted_at' => '2026-01-02 10:00:00', 'is_private' => 0, 'side_thread_source_id' => 2, 'side_thread_user_id' => self::PASH],
            ],
            'discussion_tag' => [
                ['discussion_id' => 50, 'tag_id' => self::DESTINATION_TAG],
            ],
            Post::class => [
                ['id' => 51, 'discussion_id' => 50, 'number' => 1, 'user_id' => self::PASH, 'type' => 'comment', 'content' => '<t><p>Leaked?</p></t>', 'created_at' => '2026-01-02 10:00:00', 'is_private' => 0],
            ],
        ]);

        $this->assertSame(404, $this->get('/api/discussions/50', self::BOB)->getStatusCode());
        $this->assertSame(404, $this->get('/api/discussions/50')->getStatusCode(), 'guests');
        $this->assertSame(404, $this->get('/api/posts/51', self::BOB)->getStatusCode());
        $this->assertSame(200, $this->get('/api/discussions/50', self::MOD)->getStatusCode());

        $listed = array_column($this->json($this->get('/api/discussions?filter[tag]=side-threads', self::BOB))['data'], 'id');
        $this->assertNotContains('50', $listed);
    }

    public function test_the_side_thread_names_its_source(): void
    {
        $thread = $this->makeSideThread();

        $body = $this->json($this->get("/api/discussions/$thread->id", self::BOB));

        $this->assertTrue($body['data']['attributes']['isSideThread']);
        $this->assertSame('1', $body['data']['relationships']['sideThreadSource']['data']['id']);
        $this->assertContains('1', array_column(array_filter($body['included'], fn ($r) => $r['type'] === 'discussions'), 'id'));
    }

    public function test_the_member_is_told_where_his_reply_goes(): void
    {
        $before = $this->json($this->get('/api/discussions/1', self::PASH))['data']['attributes'];
        $this->assertTrue($before['repliesGoToSideThread']);
        $this->assertNull($before['mySideThreadId']);

        $thread = $this->makeSideThread();

        $after = $this->json($this->get('/api/discussions/1', self::PASH))['data']['attributes'];
        $this->assertSame((int) $thread->id, $after['mySideThreadId']);

        // Others get the answer for their own replies (false), never his.
        $others = $this->json($this->get('/api/discussions/1', self::BOB))['data']['attributes'];
        $this->assertFalse($others['repliesGoToSideThread']);
        $this->assertNull($others['mySideThreadId']);
    }
}
