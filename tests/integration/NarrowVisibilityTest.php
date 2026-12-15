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

/**
 * The side-thread visibility rule checks only the discussions that have side
 * threads, and adds nothing to the SQL while none exist.
 */
class NarrowVisibilityTest extends SideThreadsTestCase
{
    /**
     * A side thread made directly in the database: 50 of the staff-only
     * discussion 2, or an orphan with no source.
     */
    protected function sideThreadRow(int $id, ?int $sourceId): void
    {
        $this->prepareDatabase([
            Discussion::class => [
                ['id' => $id, 'title' => 'Side', 'user_id' => self::PASH, 'first_post_id' => $id + 1, 'last_post_id' => $id + 1, 'last_post_number' => 1, 'comment_count' => 1, 'created_at' => '2026-01-02 10:00:00', 'last_posted_at' => '2026-01-02 10:00:00', 'is_private' => 0, 'side_thread_source_id' => $sourceId, 'side_thread_user_id' => self::PASH],
            ],
            'discussion_tag' => [
                ['discussion_id' => $id, 'tag_id' => self::DESTINATION_TAG],
            ],
            Post::class => [
                ['id' => $id + 1, 'discussion_id' => $id, 'number' => 1, 'user_id' => self::PASH, 'type' => 'comment', 'content' => '<t><p>Side</p></t>', 'created_at' => '2026-01-02 10:00:00', 'is_private' => 0],
            ],
        ]);
    }

    /**
     * @return list<string> the discussion-list SQL run for one request
     */
    protected function listingSql(int $as): array
    {
        $db = $this->database();
        $db->flushQueryLog();
        $db->enableQueryLog();

        $response = $this->get('/api/discussions', $as);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $db->disableQueryLog();

        return array_values(array_filter(
            array_column($db->getQueryLog(), 'query'),
            fn ($sql) => str_starts_with($sql, 'select') && str_contains($sql, 'from `discussions`') && str_contains($sql, 'limit')
        ));
    }

    protected function listed(int $as, string $query = '?filter[tag]=side-threads'): array
    {
        return array_column($this->json($this->get('/api/discussions'.$query, $as))['data'], 'id');
    }

    public function test_no_side_threads_no_extra_sql(): void
    {
        $sql = $this->listingSql(self::BOB);

        $this->assertNotEmpty($sql);
        foreach ($sql as $statement) {
            $this->assertStringNotContainsString('side_thread_source_id', $statement);
        }
    }

    public function test_the_check_is_limited_to_discussions_that_have_side_threads(): void
    {
        $this->makeSideThread(self::PASH, 1);

        $sql = implode("\n", $this->listingSql(self::BOB));

        // A plain list of visible sources, no nested "visible discussions"
        // query rebuilt inside every discussion query.
        $this->assertMatchesRegularExpression('/`discussions`\.`side_thread_source_id` in \(\?\)/', $sql);
        $this->assertStringNotContainsString('`side_thread_source_id` in (select', $sql);
    }

    public function test_public_and_restricted_side_threads_side_by_side(): void
    {
        // Fixtures first: prepareDatabase has no effect once the app booted.
        $this->sideThreadRow(50, 2);
        $public = $this->makeSideThread(self::PASH, 1);

        $this->assertContains((string) $public->id, $this->listed(self::BOB));
        $this->assertNotContains('50', $this->listed(self::BOB));
        $this->assertSame(404, $this->get('/api/discussions/50', self::BOB)->getStatusCode());
        $this->assertSame(404, $this->get('/api/posts/51', self::BOB)->getStatusCode());

        $this->assertContains((string) $public->id, $this->listed(self::MOD));
        $this->assertContains('50', $this->listed(self::MOD));

        // Ordinary discussions are untouched by the rule.
        $this->assertContains('1', $this->listed(self::BOB, ''));
        $this->assertContains('5', $this->listed(self::BOB, ''));
    }

    public function test_a_restricted_side_thread_stays_restricted_after_its_member_is_deleted(): void
    {
        $this->sideThreadRow(50, 2);
        $this->prepareDatabase([
            Post::class => [
                ['id' => 52, 'discussion_id' => 50, 'number' => 2, 'user_id' => self::MOD, 'type' => 'comment', 'content' => '<t><p>Staff reply</p></t>', 'created_at' => '2026-01-02 11:00:00', 'is_private' => 0],
            ],
        ]);

        $response = $this->send($this->request('DELETE', '/api/users/'.self::PASH, ['authenticatedAs' => 1]));
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());

        $this->assertNotNull($this->database()->table('discussions')->find(50));
        $this->assertNotNull($this->database()->table('posts')->find(52), 'other people\'s posts survive');
        $this->assertSame(404, $this->get('/api/discussions/50', self::BOB)->getStatusCode());
        $this->assertSame(404, $this->get('/api/posts/52', self::BOB)->getStatusCode());
        $this->assertNotContains('50', $this->listed(self::BOB));
        $this->assertContains('50', $this->listed(self::MOD));
    }

    public function test_an_orphan_side_thread_is_staff_only_even_when_it_is_the_only_one(): void
    {
        $this->sideThreadRow(60, null);

        $this->assertSame(404, $this->get('/api/discussions/60', self::BOB)->getStatusCode());
        $this->assertSame(404, $this->get('/api/discussions/60')->getStatusCode(), 'guests');
        $this->assertSame(200, $this->get('/api/discussions/60', self::MOD)->getStatusCode());
        $this->assertContains('1', $this->listed(self::BOB, ''));
    }

    public function test_the_first_reply_sees_its_new_side_thread_in_the_same_request(): void
    {
        // The reply request checks visibility of the source before the side
        // thread exists; the answer must still carry the side thread.
        $response = $this->send($this->request('POST', '/api/posts', [
            'authenticatedAs' => self::PASH,
            'json' => [
                'data' => [
                    'type' => 'posts',
                    'attributes' => ['content' => 'First'],
                    'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]],
                ],
            ],
        ])->withQueryParams(['include' => 'discussion']));

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $thread = $this->sideThreadOf(1, self::PASH);
        $body = $this->json($response);
        $this->assertSame((string) $thread->id, $body['data']['relationships']['discussion']['data']['id']);
        $this->assertContains((string) $thread->id, array_column(array_filter($body['included'] ?? [], fn ($r) => $r['type'] === 'discussions'), 'id'));
    }
}
