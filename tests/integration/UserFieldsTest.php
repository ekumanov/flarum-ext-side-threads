<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Tests\integration;

class UserFieldsTest extends SideThreadsTestCase
{
    private function attributes(int $userId, ?int $as): array
    {
        return $this->json($this->get("/api/users/$userId", $as))['data']['attributes'] ?? [];
    }

    private function flag(int $as, int $userId, bool $value)
    {
        return $this->send($this->request('PATCH', "/api/users/$userId", [
            'authenticatedAs' => $as,
            'json' => ['data' => ['type' => 'users', 'id' => (string) $userId, 'attributes' => ['isSideThreaded' => $value]]],
        ]));
    }

    public function test_staff_and_the_member_himself_see_the_flag_others_do_not(): void
    {
        $this->assertTrue($this->attributes(self::PASH, self::MOD)['isSideThreaded']);
        $this->assertTrue($this->attributes(self::PASH, self::PASH)['isSideThreaded']);
        $this->assertArrayNotHasKey('isSideThreaded', $this->attributes(self::PASH, self::BOB));
        $this->assertArrayNotHasKey('isSideThreaded', $this->attributes(self::PASH, null));

        $this->assertTrue($this->attributes(self::PASH, self::MOD)['canEditSideThreadMode']);
        $this->assertArrayNotHasKey('canEditSideThreadMode', $this->attributes(self::PASH, self::BOB));
    }

    public function test_a_public_badge_shows_the_flag_to_everyone(): void
    {
        $this->setting('ekumanov-side-threads.public_badge', '1');

        $this->assertTrue($this->attributes(self::PASH, self::BOB)['isSideThreaded']);
        $this->assertFalse($this->attributes(self::BOB, self::ALICE)['isSideThreaded']);
    }

    public function test_a_moderator_can_set_and_clear_the_flag(): void
    {
        $this->assertSame(200, $this->flag(self::MOD, self::BOB, true)->getStatusCode());
        $this->assertNotNull($this->database()->table('users')->where('id', self::BOB)->value('side_threaded_at'));

        $this->assertSame(200, $this->flag(self::MOD, self::BOB, false)->getStatusCode());
        $this->assertNull($this->database()->table('users')->where('id', self::BOB)->value('side_threaded_at'));
    }

    public function test_a_member_cannot_set_the_flag(): void
    {
        $this->flag(self::BOB, self::ALICE, true);
        $this->assertNull($this->database()->table('users')->where('id', self::ALICE)->value('side_threaded_at'));

        // Nor clear his own.
        $this->flag(self::PASH, self::PASH, false);
        $this->assertNotNull($this->database()->table('users')->where('id', self::PASH)->value('side_threaded_at'));
    }
}
