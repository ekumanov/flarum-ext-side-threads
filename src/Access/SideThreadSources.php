<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Access;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use WeakMap;

/**
 * Which discussions have side threads: read once per actor instance (in
 * effect, once per request), so the visibility scope can check only those
 * instead of every discussion the actor can see.
 */
class SideThreadSources
{
    /** @var WeakMap<User, array{any: bool, ids: list<int>}>|null */
    private static ?WeakMap $sources = null;

    /** @var WeakMap<User, list<int>>|null */
    private static ?WeakMap $visible = null;

    public function __construct(
        protected ConnectionInterface $db
    ) {
    }

    /**
     * @return array{any: bool, ids: list<int>} any: whether a single side
     *   thread exists (orphans included); ids: the sources that have one.
     */
    public function for(User $actor): array
    {
        self::$sources ??= new WeakMap();

        return self::$sources[$actor] ??= $this->read();
    }

    /**
     * The sources with side threads that $actor can see, worked out once by
     * $resolve (given the source ids) and held for the rest of the request.
     *
     * @param callable(list<int>): list<int> $resolve
     * @return list<int>
     */
    public function visibleTo(User $actor, callable $resolve): array
    {
        self::$visible ??= new WeakMap();

        if (isset(self::$visible[$actor])) {
            return self::$visible[$actor];
        }

        $ids = $this->for($actor)['ids'];

        return self::$visible[$actor] = $ids ? $resolve($ids) : [];
    }

    /**
     * Forget what's held: a side thread was just created.
     */
    public static function flush(): void
    {
        self::$sources = null;
        self::$visible = null;
    }

    private function read(): array
    {
        $sources = $this->db->table('discussions')
            ->whereNotNull('side_thread_user_id')
            ->distinct()
            ->pluck('side_thread_source_id');

        return [
            'any' => $sources->isNotEmpty(),
            'ids' => $sources->filter()->map(fn ($id) => (int) $id)->values()->all(),
        ];
    }
}
