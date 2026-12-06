<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Tests\integration;

class PolicyTest extends SideThreadsTestCase
{
    private function patch(int $as, int $discussionId, array $data)
    {
        return $this->send($this->request('PATCH', "/api/discussions/$discussionId", [
            'authenticatedAs' => $as,
            'json' => ['data' => ['type' => 'discussions', 'id' => (string) $discussionId] + $data],
        ]));
    }

    public function test_the_member_cannot_rename_his_side_thread_but_a_moderator_can(): void
    {
        $thread = $this->makeSideThread();

        $this->assertSame(403, $this->patch(self::PASH, $thread->id, ['attributes' => ['title' => 'Mine now']])->getStatusCode());
        $this->assertSame(200, $this->patch(self::MOD, $thread->id, ['attributes' => ['title' => 'Renamed by mod']])->getStatusCode());
    }

    public function test_the_member_cannot_hide_his_side_thread(): void
    {
        $thread = $this->makeSideThread();

        $this->assertSame(403, $this->patch(self::PASH, $thread->id, ['attributes' => ['isHidden' => true]])->getStatusCode());
        $this->assertNull($this->database()->table('discussions')->where('id', $thread->id)->value('hidden_at'));
    }

    public function test_the_member_cannot_retag_his_side_thread(): void
    {
        $thread = $this->makeSideThread();

        $response = $this->patch(self::PASH, $thread->id, ['relationships' => ['tags' => ['data' => [['type' => 'tags', 'id' => '1']]]]]);

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(
            [self::DESTINATION_TAG],
            $this->database()->table('discussion_tag')->where('discussion_id', $thread->id)->pluck('tag_id')->map(fn ($id) => (int) $id)->all()
        );
    }

    public function test_a_locked_source_locks_its_side_thread(): void
    {
        $this->extension('flarum-lock');

        $thread = $this->makeSideThread();
        $this->database()->table('discussions')->where('id', 1)->update(['is_locked' => true]);

        $this->assertSame(403, $this->reply(self::BOB, $thread->id)->getStatusCode());
    }

    public function test_the_member_cannot_take_the_destination_tag_off_his_new_discussion(): void
    {
        $this->setting('ekumanov-side-threads.tag_new_discussions', '1');

        $created = $this->send($this->request('POST', '/api/discussions', [
            'authenticatedAs' => self::PASH,
            'json' => ['data' => [
                'type' => 'discussions',
                'attributes' => ['title' => 'A new idea', 'content' => 'Hear me out'],
                'relationships' => ['tags' => ['data' => [['type' => 'tags', 'id' => '1']]]],
            ]],
        ]));
        $id = (int) $this->json($created)['data']['id'];

        $this->assertSame(403, $this->patch(self::PASH, $id, ['relationships' => ['tags' => ['data' => [['type' => 'tags', 'id' => '1']]]]])->getStatusCode());
    }
}
