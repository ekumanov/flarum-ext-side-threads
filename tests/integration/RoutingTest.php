<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Tests\integration;

use Ekumanov\SideThreads\SideThreads;
use Flarum\Discussion\Discussion;
use Flarum\User\User;

class RoutingTest extends SideThreadsTestCase
{
    public function test_reply_by_side_threaded_member_goes_to_a_side_thread(): void
    {
        $response = $this->reply(self::PASH, 1, 'My take');

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $thread = $this->sideThreadOf(1, self::PASH);
        $this->assertNotNull($thread, 'side thread created');

        $post = $this->json($response)['data'];
        $this->assertSame((string) $thread->id, $post['relationships']['discussion']['data']['id'], 'the API answers with the side thread');
        $this->assertSame(1, $post['attributes']['number']);

        $this->assertSame('Bob asks about pianos', $thread->title);
        $this->assertSame(self::PASH, (int) $thread->user_id);
        $this->assertSame((int) $post['id'], (int) $thread->first_post_id);
        $this->assertSame((int) $post['id'], (int) $thread->last_post_id);
        $this->assertSame(1, (int) $thread->comment_count);

        $this->assertSame(
            [self::DESTINATION_TAG],
            $this->database()->table('discussion_tag')->where('discussion_id', $thread->id)->pluck('tag_id')->map(fn ($id) => (int) $id)->all(),
            'only the destination tag'
        );
        $this->assertSame(1, (int) $this->database()->table('tags')->where('id', self::DESTINATION_TAG)->value('discussion_count'));

        // The source is untouched: not bumped, no new comment.
        $source = $this->database()->table('discussions')->find(1);
        $this->assertSame(1, (int) $source->comment_count);
        $this->assertSame(1, (int) $source->last_post_id);
        $this->assertSame('2026-01-01 10:00:00', $source->last_posted_at);

        // ...except for one marker post pointing at the side thread.
        $markers = $this->database()->table('posts')->where('discussion_id', 1)->where('type', 'sideThreadStarted')->get();
        $this->assertCount(1, $markers);
        $this->assertSame(self::PASH, (int) $markers[0]->user_id);
        $this->assertSame(['threadId' => (int) $thread->id], json_decode($markers[0]->content, true));
        $this->assertSame(2, (int) $markers[0]->number);
    }

    public function test_later_replies_go_to_the_same_side_thread_with_one_marker(): void
    {
        $thread = $this->makeSideThread();

        $response = $this->reply(self::PASH, 1, 'And another thing');
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $this->assertSame(1, $this->database()->table('discussions')->where('side_thread_source_id', 1)->count());
        $this->assertSame((string) $thread->id, $this->json($response)['data']['relationships']['discussion']['data']['id']);
        $this->assertSame(2, (int) $this->database()->table('discussions')->where('id', $thread->id)->value('comment_count'));
        $this->assertSame(1, $this->database()->table('posts')->where('discussion_id', 1)->where('type', 'sideThreadStarted')->count());
        $this->assertSame(1, (int) $this->database()->table('discussions')->where('id', 1)->value('comment_count'));
    }

    public function test_the_marker_moves_below_new_replies_in_the_source(): void
    {
        $this->makeSideThread();
        $marker = fn () => $this->database()->table('posts')->where('discussion_id', 1)->where('type', 'sideThreadStarted')->get();

        $this->assertSame(2, (int) $marker()[0]->number);

        // Bob posts in the source, then pash replies again: the marker moves
        // below Bob's post, and is still the only one.
        $this->assertSame(201, $this->reply(self::BOB, 1, 'Meanwhile')->getStatusCode());
        $this->assertSame(201, $this->reply(self::PASH, 1, 'Again')->getStatusCode());

        $this->assertCount(1, $marker());
        $this->assertSame(4, (int) $marker()[0]->number);
        $this->assertSame(2, (int) $this->database()->table('discussions')->where('id', 1)->value('comment_count'));
    }

    public function test_his_earlier_posts_in_the_source_are_left_alone(): void
    {
        // Discussion 5 already has a reply of his from before (post 6).
        $response = $this->reply(self::PASH, 5, 'New reply');
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $this->assertSame(201, $this->reply(self::BOB, 5, 'Meanwhile')->getStatusCode());
        $this->assertSame(201, $this->reply(self::PASH, 5, 'Again')->getStatusCode());

        $this->assertNotNull($this->database()->table('posts')->find(6), 'his old comment survives');
        $this->assertSame('comment', $this->database()->table('posts')->where('id', 6)->value('type'));
        $this->assertSame(1, $this->database()->table('posts')->where('discussion_id', 5)->where('type', 'sideThreadStarted')->count());
    }

    public function test_others_answering_inside_the_side_thread_do_not_move_the_marker(): void
    {
        $thread = $this->makeSideThread();
        $this->assertSame(201, $this->reply(self::BOB, 1, 'Meanwhile')->getStatusCode());
        $this->assertSame(201, $this->reply(self::MOD, $thread->id, 'Inside the side thread')->getStatusCode());

        $this->assertSame(2, (int) $this->database()->table('posts')->where('discussion_id', 1)->where('type', 'sideThreadStarted')->value('number'));
    }

    public function test_others_reply_in_the_side_thread_and_the_source_stays_quiet(): void
    {
        $thread = $this->makeSideThread();

        $response = $this->reply(self::BOB, $thread->id, 'Answering pash');
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $this->assertSame(2, (int) $this->database()->table('discussions')->where('id', $thread->id)->value('comment_count'));
        $this->assertSame('2026-01-01 10:00:00', $this->database()->table('discussions')->where('id', 1)->value('last_posted_at'));
    }

    public function test_reply_in_his_own_discussion_stays(): void
    {
        $response = $this->reply(self::PASH, 3);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('3', $this->json($response)['data']['relationships']['discussion']['data']['id']);
        $this->assertSame(0, $this->database()->table('discussions')->whereNotNull('side_thread_user_id')->count());
    }

    public function test_reply_inside_someone_elses_side_thread_stays_there(): void
    {
        $carls = $this->makeSideThread(self::CARL);

        $response = $this->reply(self::PASH, $carls->id);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame((string) $carls->id, $this->json($response)['data']['relationships']['discussion']['data']['id']);
        $this->assertSame(1, $this->database()->table('discussions')->whereNotNull('side_thread_user_id')->count(), 'no nested side thread');
    }

    public function test_each_member_gets_his_own_side_thread(): void
    {
        $this->makeSideThread(self::PASH);
        $this->makeSideThread(self::CARL);

        $this->assertNotNull($this->sideThreadOf(1, self::PASH));
        $this->assertNotNull($this->sideThreadOf(1, self::CARL));
        $this->assertSame(2, $this->database()->table('posts')->where('discussion_id', 1)->where('type', 'sideThreadStarted')->count());
    }

    public function test_ordinary_member_reply_stays(): void
    {
        $response = $this->reply(self::BOB, 1);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('1', $this->json($response)['data']['relationships']['discussion']['data']['id']);
        $this->assertSame(2, (int) $this->database()->table('discussions')->where('id', 1)->value('comment_count'));
    }

    public function test_nothing_is_routed_without_a_destination_tag(): void
    {
        $this->setting('ekumanov-side-threads.tag_id', '');

        $response = $this->reply(self::PASH, 1);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('1', $this->json($response)['data']['relationships']['discussion']['data']['id']);
    }

    public function test_an_invalid_reply_leaves_no_side_thread_behind(): void
    {
        $response = $this->reply(self::PASH, 1, '');

        $this->assertSame(422, $response->getStatusCode());
        $this->assertNull($this->sideThreadOf(1, self::PASH));
    }

    public function test_private_discussions_are_never_routed(): void
    {
        $this->app();

        $sideThreads = resolve(SideThreads::class);
        $pash = User::find(self::PASH);

        $this->assertFalse($sideThreads->routes($pash, Discussion::find(4)));
        $this->assertTrue($sideThreads->routes($pash, Discussion::find(1)));
    }

    public function test_starting_a_discussion_is_not_routed(): void
    {
        $response = $this->send($this->request('POST', '/api/discussions', [
            'authenticatedAs' => self::PASH,
            'json' => [
                'data' => [
                    'type' => 'discussions',
                    'attributes' => ['title' => 'A new idea', 'content' => 'Hear me out'],
                    'relationships' => ['tags' => ['data' => [['type' => 'tags', 'id' => '1']]]],
                ],
            ],
        ]));

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(0, $this->database()->table('discussions')->whereNotNull('side_thread_user_id')->count());

        $id = $this->json($response)['data']['id'];
        $this->assertSame([1], $this->database()->table('discussion_tag')->where('discussion_id', $id)->pluck('tag_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_new_discussions_get_the_destination_tag_when_enabled(): void
    {
        $this->setting('ekumanov-side-threads.tag_new_discussions', '1');

        $response = $this->send($this->request('POST', '/api/discussions', [
            'authenticatedAs' => self::PASH,
            'json' => [
                'data' => [
                    'type' => 'discussions',
                    'attributes' => ['title' => 'A new idea', 'content' => 'Hear me out'],
                    'relationships' => ['tags' => ['data' => [['type' => 'tags', 'id' => '1']]]],
                ],
            ],
        ]));

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $id = $this->json($response)['data']['id'];
        $tags = $this->database()->table('discussion_tag')->where('discussion_id', $id)->pluck('tag_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $this->assertSame([1, self::DESTINATION_TAG], $tags);
    }
}
