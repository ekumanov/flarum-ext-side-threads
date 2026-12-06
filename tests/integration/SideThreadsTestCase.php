<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Tests\integration;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Psr\Http\Message\ResponseInterface;

/**
 * The cast, shared by every test:
 *
 *   1 admin          (installed)
 *   2 pash           side-threaded
 *   3 alice          ignores pash
 *   4 bob            ordinary member, ignores nobody
 *   5 mod            moderator
 *   6 carl           side-threaded too
 *
 * Tags: 1 General, 2 Side threads (hidden, the destination), 3 Internal
 * (restricted to moderators).
 *
 * Discussions: 1 bob's, in General; 2 staff-only, in Internal; 3 pash's own;
 * 4 bob's, private; 5 bob's, in General, where pash posted before being
 * side-threaded (post 6).
 */
abstract class SideThreadsTestCase extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected const PASH = 2;
    protected const ALICE = 3;
    protected const BOB = 4;
    protected const MOD = 5;
    protected const CARL = 6;

    protected const DESTINATION_TAG = 2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'fof-ignore-users', 'ekumanov-side-threads');

        // Core refuses a second post by the same user within 10 seconds.
        $this->extend((new Extend\ThrottleApi())->remove('postTimeout'));

        $past = Carbon::parse('2026-01-01 10:00:00');

        $this->prepareDatabase([
            User::class => [
                ['id' => self::PASH, 'username' => 'pash', 'email' => 'pash@machine.local', 'is_email_confirmed' => 1, 'side_threaded_at' => $past],
                ['id' => self::ALICE, 'username' => 'alice', 'email' => 'alice@machine.local', 'is_email_confirmed' => 1],
                ['id' => self::BOB, 'username' => 'bob', 'email' => 'bob@machine.local', 'is_email_confirmed' => 1],
                ['id' => self::MOD, 'username' => 'mod', 'email' => 'mod@machine.local', 'is_email_confirmed' => 1],
                ['id' => self::CARL, 'username' => 'carl', 'email' => 'carl@machine.local', 'is_email_confirmed' => 1, 'side_threaded_at' => $past],
            ],
            'group_user' => [
                ['user_id' => self::MOD, 'group_id' => Group::MODERATOR_ID],
            ],
            'ignored_user' => [
                ['user_id' => self::ALICE, 'ignored_user_id' => self::PASH, 'ignored_at' => $past],
            ],
            'tags' => [
                ['id' => 2, 'name' => 'Side threads', 'slug' => 'side-threads', 'position' => null, 'is_hidden' => 1, 'is_restricted' => 0],
                ['id' => 3, 'name' => 'Internal', 'slug' => 'internal', 'position' => 1, 'is_hidden' => 0, 'is_restricted' => 1],
            ],
            'group_permission' => [
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'tag3.viewForum'],
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'tag3.discussion.reply'],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Bob asks about pianos', 'user_id' => self::BOB, 'first_post_id' => 1, 'last_post_id' => 1, 'last_post_number' => 1, 'comment_count' => 1, 'created_at' => $past, 'last_posted_at' => $past, 'last_posted_user_id' => self::BOB, 'is_private' => 0],
                ['id' => 2, 'title' => 'Staff only', 'user_id' => self::MOD, 'first_post_id' => 2, 'last_post_id' => 2, 'last_post_number' => 1, 'comment_count' => 1, 'created_at' => $past, 'last_posted_at' => $past, 'last_posted_user_id' => self::MOD, 'is_private' => 0],
                ['id' => 3, 'title' => 'Pash explains everything', 'user_id' => self::PASH, 'first_post_id' => 3, 'last_post_id' => 3, 'last_post_number' => 1, 'comment_count' => 1, 'created_at' => $past, 'last_posted_at' => $past, 'last_posted_user_id' => self::PASH, 'is_private' => 0],
                ['id' => 4, 'title' => 'A private one', 'user_id' => self::BOB, 'first_post_id' => 4, 'last_post_id' => 4, 'last_post_number' => 1, 'comment_count' => 1, 'created_at' => $past, 'last_posted_at' => $past, 'last_posted_user_id' => self::BOB, 'is_private' => 1],
                ['id' => 5, 'title' => 'Older talk', 'user_id' => self::BOB, 'first_post_id' => 5, 'last_post_id' => 6, 'last_post_number' => 2, 'comment_count' => 2, 'created_at' => $past, 'last_posted_at' => $past, 'last_posted_user_id' => self::PASH, 'is_private' => 0],
            ],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => 1],
                ['discussion_id' => 2, 'tag_id' => 3],
                ['discussion_id' => 3, 'tag_id' => 1],
                ['discussion_id' => 5, 'tag_id' => 1],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => self::BOB, 'type' => 'comment', 'content' => '<t><p>Which piano?</p></t>', 'created_at' => $past, 'is_private' => 0],
                ['id' => 2, 'discussion_id' => 2, 'number' => 1, 'user_id' => self::MOD, 'type' => 'comment', 'content' => '<t><p>Staff talk</p></t>', 'created_at' => $past, 'is_private' => 0],
                ['id' => 3, 'discussion_id' => 3, 'number' => 1, 'user_id' => self::PASH, 'type' => 'comment', 'content' => '<t><p>All pianos are wrong</p></t>', 'created_at' => $past, 'is_private' => 0],
                ['id' => 4, 'discussion_id' => 4, 'number' => 1, 'user_id' => self::BOB, 'type' => 'comment', 'content' => '<t><p>Secret</p></t>', 'created_at' => $past, 'is_private' => 0],
                ['id' => 5, 'discussion_id' => 5, 'number' => 1, 'user_id' => self::BOB, 'type' => 'comment', 'content' => '<t><p>Older</p></t>', 'created_at' => $past, 'is_private' => 0],
                ['id' => 6, 'discussion_id' => 5, 'number' => 2, 'user_id' => self::PASH, 'type' => 'comment', 'content' => '<t><p>Older reply by pash</p></t>', 'created_at' => $past, 'is_private' => 0],
            ],
        ]);

        $this->setting('ekumanov-side-threads.tag_id', (string) self::DESTINATION_TAG);
    }

    protected function reply(int $as, int $discussionId, string $content = 'A reply'): ResponseInterface
    {
        return $this->send($this->request('POST', '/api/posts', [
            'authenticatedAs' => $as,
            'json' => [
                'data' => [
                    'type' => 'posts',
                    'attributes' => ['content' => $content],
                    'relationships' => [
                        'discussion' => ['data' => ['type' => 'discussions', 'id' => (string) $discussionId]],
                    ],
                ],
            ],
        ]));
    }

    protected function get(string $path, ?int $as = null): ResponseInterface
    {
        // The test request doesn't parse a query string by itself.
        [$path, $query] = array_pad(explode('?', $path, 2), 2, '');
        parse_str($query, $params);

        return $this->send(
            $this->request('GET', $path, $as ? ['authenticatedAs' => $as] : [])->withQueryParams($params)
        );
    }

    protected function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true) ?? [];
    }

    protected function sideThreadOf(int $sourceId, int $memberId): ?object
    {
        return $this->database()->table('discussions')
            ->where('side_thread_source_id', $sourceId)
            ->where('side_thread_user_id', $memberId)
            ->first();
    }

    /**
     * A side thread made by a real reply, for tests that start from one.
     */
    protected function makeSideThread(int $memberId = self::PASH, int $sourceId = 1): object
    {
        $response = $this->reply($memberId, $sourceId, 'Opening the side thread');
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->sideThreadOf($sourceId, $memberId);
    }
}
