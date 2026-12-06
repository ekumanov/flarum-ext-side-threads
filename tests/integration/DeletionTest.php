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
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Console\Tester\CommandTester;

class DeletionTest extends SideThreadsTestCase
{
    private function deleteDiscussion(int $id, int $as = 1): ResponseInterface
    {
        return $this->send($this->request('DELETE', "/api/discussions/$id", ['authenticatedAs' => $as]));
    }

    private function destinationCount(): int
    {
        return (int) $this->database()->table('tags')->where('id', self::DESTINATION_TAG)->value('discussion_count');
    }

    private function markersIn(int $discussionId): array
    {
        return $this->database()->table('posts')
            ->where('discussion_id', $discussionId)
            ->where('type', 'sideThreadStarted')
            ->pluck('content')
            ->map(fn ($content) => (int) json_decode($content, true)['threadId'])
            ->all();
    }

    public function test_deleting_the_source_deletes_its_side_threads(): void
    {
        $pashs = $this->makeSideThread(self::PASH);
        $carls = $this->makeSideThread(self::CARL);
        $this->assertSame(201, $this->reply(self::BOB, $pashs->id, 'Answering pash')->getStatusCode());

        $response = $this->deleteDiscussion(1);
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());

        $this->assertNull($this->database()->table('discussions')->find(1));
        $this->assertNull($this->database()->table('discussions')->find($pashs->id), 'his side thread went with the source');
        $this->assertNull($this->database()->table('discussions')->find($carls->id), 'so did the other member\'s');
        $this->assertSame(0, $this->database()->table('posts')->whereIn('discussion_id', [$pashs->id, $carls->id])->count(), 'and their posts');

        // Unrelated discussions stay.
        $this->assertNotNull($this->database()->table('discussions')->find(5));
    }

    public function test_the_destination_tag_count_is_right_after_the_cascade(): void
    {
        $pashs = $this->makeSideThread(self::PASH);
        $this->makeSideThread(self::CARL);
        $this->makeSideThread(self::PASH, 5);

        $this->assertSame(3, $this->destinationCount());

        $this->assertSame(204, $this->deleteDiscussion(1)->getStatusCode());

        $this->assertSame(1, $this->destinationCount(), 'the side thread of discussion 5 is the one left');
        $this->assertNotContains(
            (int) $pashs->id,
            [(int) $this->database()->table('tags')->where('id', self::DESTINATION_TAG)->value('last_posted_discussion_id')],
            'the tag no longer points at a deleted side thread'
        );
    }

    public function test_a_hidden_side_thread_is_not_counted_off_twice(): void
    {
        $pashs = $this->makeSideThread(self::PASH);
        $this->makeSideThread(self::CARL);

        $response = $this->send($this->request('PATCH', "/api/discussions/$pashs->id", [
            'authenticatedAs' => 1,
            'json' => ['data' => ['type' => 'discussions', 'id' => (string) $pashs->id, 'attributes' => ['isHidden' => true]]],
        ]));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(1, $this->destinationCount());

        $this->assertSame(204, $this->deleteDiscussion(1)->getStatusCode());

        $this->assertSame(0, $this->destinationCount());
    }

    public function test_an_empty_side_thread_in_the_cascade_is_not_counted_off(): void
    {
        // Empty: its reply was rejected, so it was never counted in the tag.
        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 60, 'title' => 'Bob asks about pianos', 'user_id' => self::CARL, 'first_post_id' => null, 'comment_count' => 0, 'created_at' => '2026-01-01 10:00:00', 'is_private' => 0, 'side_thread_source_id' => 1, 'side_thread_user_id' => self::CARL],
            ],
            'discussion_tag' => [
                ['discussion_id' => 60, 'tag_id' => self::DESTINATION_TAG],
            ],
        ]);

        $this->makeSideThread(self::PASH);
        $this->makeSideThread(self::PASH, 5);
        $this->assertSame(2, $this->destinationCount());

        $this->assertSame(204, $this->deleteDiscussion(1)->getStatusCode());

        $this->assertNull($this->database()->table('discussions')->find(60));
        $this->assertSame(1, $this->destinationCount());
    }

    public function test_deleting_the_source_outside_the_api_deletes_its_side_threads(): void
    {
        $pashs = $this->makeSideThread(self::PASH);
        $this->makeSideThread(self::PASH, 5);
        $this->assertSame(2, $this->destinationCount());

        Discussion::query()->findOrFail(1)->delete();

        $this->assertNull($this->database()->table('discussions')->find($pashs->id));
        $this->assertSame(1, $this->destinationCount());
    }

    public function test_deleting_a_side_thread_removes_its_marker_from_the_source(): void
    {
        // Discussion 5 holds an ordinary comment of his from before (post 6).
        $pashs = $this->makeSideThread(self::PASH, 5);
        $carls = $this->makeSideThread(self::CARL, 5);
        $this->assertSame(201, $this->reply(self::BOB, 5, 'Meanwhile')->getStatusCode());
        $this->assertSame(201, $this->reply(self::PASH, 5, 'Again')->getStatusCode());

        $this->assertEqualsCanonicalizing([(int) $pashs->id, (int) $carls->id], $this->markersIn(5));

        $response = $this->deleteDiscussion($pashs->id);
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());

        $this->assertNull($this->database()->table('discussions')->find($pashs->id));
        $this->assertSame([(int) $carls->id], $this->markersIn(5), 'only the other member\'s marker is left');
        $this->assertSame('comment', $this->database()->table('posts')->where('id', 6)->value('type'), 'his old comment stays');
        $this->assertNotNull($this->database()->table('discussions')->find(5), 'the source stays');
        $this->assertSame(1, $this->destinationCount());
    }

    public function test_the_sweep_leaves_the_tag_count_alone(): void
    {
        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 60, 'title' => 'Bob asks about pianos', 'user_id' => self::PASH, 'first_post_id' => null, 'comment_count' => 0, 'created_at' => '2026-01-01 10:00:00', 'is_private' => 0, 'side_thread_source_id' => 1, 'side_thread_user_id' => self::PASH],
            ],
            'discussion_tag' => [
                ['discussion_id' => 60, 'tag_id' => self::DESTINATION_TAG],
            ],
        ]);

        $this->makeSideThread(self::PASH, 5);
        $this->assertSame(1, $this->destinationCount());

        $tester = new CommandTester(resolve(SweepCommand::class));
        $tester->execute([]);

        $this->assertNull($this->database()->table('discussions')->find(60));
        $this->assertSame(1, $this->destinationCount(), 'it was never counted, so it is not counted off');
    }
}
