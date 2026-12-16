<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads;

use Carbon\Carbon;
use Ekumanov\SideThreads\Access\HiddenAuthors;
use Ekumanov\SideThreads\Event\PostsMoved;
use Ekumanov\SideThreads\Notification\PostMovedToSideThreadBlueprint;
use Ekumanov\SideThreads\Post\SideThreadStartedPost;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Started;
use Flarum\Foundation\ValidationException;
use Flarum\Notification\NotificationSyncer;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Moderators moving existing posts into a side thread, and back.
 *
 * Posts are ordered and addressed by their number within a discussion, so a
 * move is more than a new discussion_id:
 *
 * - The source keeps a gap where the post was. Gaps are normal (deleted posts
 *   leave them too), so the source is never renumbered: every other post in it
 *   keeps its number and its links. The first gap takes the "continued in a
 *   side thread" marker, so readers meet it where the posts used to be.
 * - The side thread is renumbered by date, since older posts can arrive after
 *   newer ones. Side threads are short, and few people link into them.
 * - Each moved post's original number is kept (side_thread_moves), so moving
 *   it back puts it in exactly the same place.
 */
class SideThreadMover
{
    public const MOVES_TABLE = 'side_thread_moves';

    public function __construct(
        protected SideThreads $sideThreads,
        protected HiddenAuthors $hiddenAuthors,
        protected ConnectionInterface $db,
        protected Dispatcher $events,
        protected NotificationSyncer $notifications,
        protected LoggerInterface $logger
    ) {
    }

    /**
     * Move $post (and, with $withReplies, the posts in its discussion that
     * mention it) into a side thread of its discussion.
     *
     * @param string|int $target 'new': the side thread of the post's author,
     *   started if he has none here yet; a discussion id: that side thread of
     *   this discussion.
     * @param bool $flag also send the side thread's member's future replies in
     *   this discussion there (the per-discussion flag).
     * @return array{thread: Discussion, posts: Collection<int, Post>, created: bool}
     */
    public function move(Post $post, string|int $target, bool $flag, bool $withReplies, User $actor): array
    {
        $source = $post->discussion;

        if (! $source instanceof Discussion || ! $this->sideThreads->takesSideThreads($source)) {
            throw new ValidationException(['post' => 'Posts in this discussion can\'t go to a side thread.']);
        }

        $this->assertMovable($post, $source);

        [$thread, $member] = $this->resolveTarget($post, $source, $target);

        if (! $this->canSeeSideThreadOf($post->user, $member)) {
            throw new ValidationException(['post' => 'The author of this post ignores '.$member->display_name.' and could no longer see it there.']);
        }

        $posts = new Collection([$post]);

        if ($withReplies) {
            $posts = $posts->merge($this->repliesTo($post, $source, $actor, $member));
        }

        $posts = $posts->sortBy([['created_at', 'asc'], ['id', 'asc']])->values();

        $created = false;

        $this->db->transaction(function () use ($posts, $source, &$thread, $member, $actor, &$created) {
            $thread ??= $this->sideThreads->findOrCreate($source, $member);
            // A side thread can exist with no posts yet (its first reply was
            // rejected): it was never announced either, so it counts as new.
            $created = $thread->first_post_id === null;

            $now = Carbon::now();
            $ids = $posts->pluck('id')->all();

            $this->db->table(self::MOVES_TABLE)->whereIn('post_id', $ids)->delete();
            $this->db->table(self::MOVES_TABLE)->insert($posts->map(fn (Post $p) => [
                'post_id' => $p->id,
                'source_discussion_id' => $source->id,
                'original_number' => $p->number,
                'moved_by' => $actor->id,
                'moved_at' => $now,
            ])->all());

            $this->db->table('posts')->whereIn('id', $ids)->update([
                'discussion_id' => $thread->id,
                'number' => null,
            ]);

            $this->renumber($thread);

            $this->placeMarkerAfterMove($source, $thread, $posts);

            $this->refreshThread($thread);
            $this->refreshSource($source);
        });

        self::flush();

        if ($created) {
            $this->events->dispatch(new Started($thread, $member));
        }

        if ($flag && $this->sideThreads->canBeFlaggedIn($source, $member)) {
            $this->sideThreads->flag($source, $member, $actor);
        }

        $moved = Post::query()->whereIn('id', $posts->pluck('id'))->with('user')->orderBy('number')->get();

        $this->notifyAuthors($moved, $thread, $source, $actor);
        $this->events->dispatch(new PostsMoved($moved->all(), $source, $thread, $actor));

        return ['thread' => $thread, 'posts' => $moved, 'created' => $created];
    }

    /**
     * Put a moved post back where it was in its discussion. A side thread left
     * with no posts goes, and takes its marker with it.
     *
     * @return array{source: Discussion, number: int, threadDeleted: bool}
     */
    public function moveBack(Post $post, User $actor): array
    {
        $row = $this->db->table(self::MOVES_TABLE)->where('post_id', $post->id)->first();
        $thread = $post->discussion;

        if (! $row || ! $thread instanceof Discussion || (int) $thread->side_thread_source_id !== (int) $row->source_discussion_id) {
            throw new ValidationException(['post' => 'This post wasn\'t moved here from its discussion.']);
        }

        $source = Discussion::query()->find($row->source_discussion_id);

        if (! $source) {
            throw new ValidationException(['post' => 'The discussion this post came from no longer exists.']);
        }

        $number = (int) $row->original_number;
        $threadDeleted = false;

        $this->db->transaction(function () use ($post, $thread, $source, &$number, &$threadDeleted) {
            // Hidden comments count too: deleting the side thread would take them.
            $remaining = $this->allComments($thread)->where('id', '!=', $post->id)->count();
            $marker = $this->marker($source, $thread);

            // The marker sits in the gap of the first moved post: give it the
            // next gap, or the end, or nothing if the side thread is emptied.
            if ($marker && (int) $marker->number === $number) {
                if ($remaining === 0) {
                    $marker->delete();
                } else {
                    $this->db->table('posts')->where('id', $marker->id)->update(['number' => $this->nextMarkerSlot($source, $thread, $post)]);
                }
            }

            // Its number was taken in the meantime (it was the last post, and
            // the next reply got it): the end is the nearest place left.
            if ($this->occupied($source, $number)) {
                $number = $this->nextNumber($source);
            }

            $this->db->table('posts')->where('id', $post->id)->update([
                'discussion_id' => $source->id,
                'number' => $number,
            ]);
            $this->db->table(self::MOVES_TABLE)->where('post_id', $post->id)->delete();

            if ($remaining === 0) {
                $this->deleteThread($thread);
                $threadDeleted = true;
            } else {
                $this->refreshThread($thread);
                $this->refreshMoveNotifications($thread);
            }

            $this->refreshSource($source);
        });

        self::flush();

        $post = Post::query()->find($post->id);
        $this->events->dispatch(new PostsMoved([$post], $thread, $source, $actor));

        return ['source' => $source, 'number' => $number, 'threadDeleted' => $threadDeleted];
    }

    /**
     * Ids of every post that was moved into a side thread and can go back,
     * read once per request: post serialization asks for each post.
     *
     * @var array<int, true>|null
     */
    private static ?array $movedIds = null;

    public function wasMoved(Post $post): bool
    {
        self::$movedIds ??= array_fill_keys(
            $this->db->table(self::MOVES_TABLE)->pluck('post_id')->map(fn ($id) => (int) $id)->all(),
            true
        );

        return isset(self::$movedIds[(int) $post->id]);
    }

    public static function flush(): void
    {
        self::$movedIds = null;
    }

    private function assertMovable(Post $post, Discussion $source): void
    {
        if ($post->type !== CommentPost::$type) {
            throw new ValidationException(['post' => 'Only comments can go to a side thread.']);
        }

        if ((int) $post->id === (int) $source->first_post_id) {
            throw new ValidationException(['post' => 'The first post of a discussion can\'t go to a side thread.']);
        }
    }

    /**
     * @return array{0: ?Discussion, 1: User} the side thread (null: to be
     *   started) and its member.
     */
    private function resolveTarget(Post $post, Discussion $source, string|int $target): array
    {
        if ($target === 'new') {
            $member = $post->user;

            if (! $member) {
                throw new ValidationException(['target' => 'This post has no author to start a side thread for.']);
            }

            // Same rule as routing: never in his own discussion.
            if ((int) $source->user_id === (int) $member->id) {
                throw new ValidationException(['target' => 'The discussion\'s own author can\'t have a side thread of it.']);
            }

            return [$this->sideThreads->find($source, $member), $member];
        }

        $thread = is_int($target) || ctype_digit((string) $target)
            ? Discussion::query()->where('side_thread_source_id', $source->id)->find((int) $target)
            : null;

        $member = $thread ? User::query()->find($thread->side_thread_user_id) : null;

        if (! $thread || ! $member) {
            throw new ValidationException(['target' => 'No such side thread of this discussion.']);
        }

        return [$thread, $member];
    }

    /**
     * Whoever ignores a globally side-threaded member can't see his side
     * threads: don't move their posts where they'd lose them.
     */
    private function canSeeSideThreadOf(?User $author, User $member): bool
    {
        return $author === null || ! in_array((int) $member->id, $this->hiddenAuthors->for($author), true);
    }

    /**
     * The comments in $source that mention $post, where the move is allowed.
     * Any that can't go (the first post, an author who'd lose sight of it)
     * stay where they are.
     *
     * @return Collection<int, Post>
     */
    private function repliesTo(Post $post, Discussion $source, User $actor, User $member): Collection
    {
        if (! $this->db->getSchemaBuilder()->hasTable('post_mentions_post')) {
            return new Collection();
        }

        $ids = $this->db->table('post_mentions_post')->where('mentions_post_id', $post->id)->pluck('post_id');

        if ($ids->isEmpty()) {
            return new Collection();
        }

        // Post subclasses share the table with no type scope of their own.
        return new Collection(CommentPost::query()
            ->whereVisibleTo($actor)
            ->where('type', CommentPost::$type)
            ->where('discussion_id', $source->id)
            ->where('id', '!=', $source->first_post_id)
            ->whereIn('id', $ids)
            ->with('user')
            ->get()
            ->filter(fn (Post $reply) => $this->canSeeSideThreadOf($reply->user, $member))
            ->all());
    }

    /**
     * Number every post of the side thread 1, 2, 3… by date. Two passes: the
     * (discussion_id, number) index is unique, and NULLs don't collide.
     */
    private function renumber(Discussion $thread): void
    {
        $ids = $this->db->table('posts')
            ->where('discussion_id', $thread->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (! $ids) {
            return;
        }

        $this->db->table('posts')->where('discussion_id', $thread->id)->update(['number' => null]);

        $cases = implode(' ', array_map(fn (int $id, int $i) => 'WHEN '.$id.' THEN '.($i + 1), $ids, array_keys($ids)));

        $this->db->table('posts')->whereIn('id', $ids)->update([
            'number' => $this->db->raw('CASE '.$this->db->getQueryGrammar()->wrap('id').' '.$cases.' END'),
        ]);

        $this->refreshMoveNotifications($thread);
    }

    /**
     * A "moved to a side thread" notification opens the thread at a number,
     * stored when it was sent. Renumbering, or a post moving back, can give
     * that number to someone else's post: point each of the thread's move
     * notifications at the first of ITS posts still in the thread, or at the
     * thread's start (null) once none is left. The post ids are in the data.
     */
    private function refreshMoveNotifications(Discussion $thread): void
    {
        $rows = $this->db->table('notifications')
            ->where('type', PostMovedToSideThreadBlueprint::getType())
            ->where('subject_id', $thread->id)
            ->get(['id', 'data']);

        foreach ($rows as $row) {
            $data = json_decode((string) $row->data, true);

            if (! is_array($data) || empty($data['postIds']) || ! is_array($data['postIds'])) {
                continue;
            }

            $first = $this->db->table('posts')
                ->whereIn('id', array_map('intval', $data['postIds']))
                ->where('discussion_id', $thread->id)
                ->whereNull('hidden_at')
                ->min('number');
            $number = $first === null ? null : (int) $first;

            if (($data['number'] ?? null) !== $number) {
                $data['number'] = $number;
                $this->db->table('notifications')->where('id', $row->id)->update(['data' => json_encode($data)]);
            }
        }
    }

    private function marker(Discussion $source, Discussion $thread): ?SideThreadStartedPost
    {
        return SideThreadStartedPost::of((int) $source->id, $thread)->first();
    }

    /**
     * Where the marker goes after posts left the source.
     *
     * Core numbers a new reply MAX(number) + 1. If the move took the end of
     * the discussion, the freed numbers would go to the next replies, and a
     * post moved back later would land at the end instead of its place. So
     * then the marker takes the highest freed number (a new marker, or the
     * existing one moved there): the gaps below it stay free. It also sits at
     * the end, where his next reply would move it anyway.
     *
     * Otherwise a new marker takes the first gap, where the posts used to be,
     * and an existing one stays put.
     *
     * @param Collection<int, Post> $posts the moved posts, with their original numbers
     */
    private function placeMarkerAfterMove(Discussion $source, Discussion $thread, Collection $posts): void
    {
        $byNumber = $posts->sortBy('number')->values();
        $first = $byNumber->first();
        $last = $byNumber->last();
        $marker = $this->marker($source, $thread);

        $tookTheEnd = ! $this->db->table('posts')
            ->where('discussion_id', $source->id)
            ->where('number', '>', $last->number)
            ->exists();

        if ($tookTheEnd) {
            if ($marker) {
                $this->db->table('posts')->where('id', $marker->id)->update(['number' => (int) $last->number]);
            } else {
                $this->placeMarker($source, $thread, (int) $last->number, $first->created_at);
            }
        } elseif (! $marker) {
            $this->placeMarker($source, $thread, (int) $first->number, $first->created_at);
        }
    }

    private function placeMarker(Discussion $source, Discussion $thread, int $number, $createdAt): void
    {
        $marker = SideThreadStartedPost::mark($source, $thread);
        $marker->created_at = $createdAt;
        // Saving numbers it at the end (Post::boot); then into the gap.
        $marker->save();

        $this->db->table('posts')->where('id', $marker->id)->update(['number' => $number]);
    }

    /**
     * Where the marker goes when the post whose gap it sits in moves back:
     * the next gap left by a post still in the side thread, else the end.
     */
    private function nextMarkerSlot(Discussion $source, Discussion $thread, Post $leaving): int
    {
        $gaps = $this->db->table(self::MOVES_TABLE)
            ->join('posts', 'posts.id', '=', self::MOVES_TABLE.'.post_id')
            ->where(self::MOVES_TABLE.'.source_discussion_id', $source->id)
            ->where('posts.discussion_id', $thread->id)
            ->where('posts.id', '!=', $leaving->id)
            ->orderBy(self::MOVES_TABLE.'.original_number')
            ->pluck(self::MOVES_TABLE.'.original_number');

        foreach ($gaps as $gap) {
            if (! $this->occupied($source, (int) $gap)) {
                return (int) $gap;
            }
        }

        return $this->nextNumber($source);
    }

    private function occupied(Discussion $discussion, int $number): bool
    {
        return $this->db->table('posts')->where('discussion_id', $discussion->id)->where('number', $number)->exists();
    }

    private function nextNumber(Discussion $discussion): int
    {
        return (int) $this->db->table('posts')->where('discussion_id', $discussion->id)->max('number') + 1;
    }

    /**
     * First post, last post and counts of the side thread. Its author stays
     * its member even when an older post by someone else now opens it: the
     * hard hide for his ignorers keys on the discussion's author.
     */
    private function refreshThread(Discussion $thread): void
    {
        /** @var Post|null $first */
        $first = $this->allComments($thread)->orderBy('number')->first();

        if ($first) {
            $thread->first_post_id = $first->id;
            $thread->created_at = $first->created_at;
        }

        $thread->refreshCommentCount();
        $thread->refreshParticipantCount();
        $thread->refreshLastPost();
        $thread->save();
    }

    /**
     * Every comment, hidden and unapproved ones included: core's comments()
     * leaves those out.
     */
    private function allComments(Discussion $discussion)
    {
        return $discussion->posts()->where('type', CommentPost::$type);
    }

    private function refreshSource(Discussion $source): void
    {
        $source->refreshCommentCount();
        $source->refreshParticipantCount();
        $source->refreshLastPost();
        $source->save();
    }

    /**
     * Delete a side thread its last post just left, the way a moderator's
     * delete would: the Deleted event goes out (tag and user counts), and
     * DeleteSideThreadsWithSource takes its marker.
     */
    private function deleteThread(Discussion $thread): void
    {
        $thread->delete();

        foreach ($thread->releaseEvents() as $event) {
            $this->events->dispatch($event);
        }
    }

    /**
     * @param Collection<int, Post> $posts
     */
    private function notifyAuthors(Collection $posts, Discussion $thread, Discussion $source, User $actor): void
    {
        try {
            $posts
                ->filter(fn (Post $post) => $post->user_id !== null && (int) $post->user_id !== (int) $actor->id)
                ->groupBy('user_id')
                ->each(function (Collection $own) use ($thread, $source) {
                    $user = $own->first()->user;

                    if (! $user) {
                        return;
                    }

                    $this->notifications->sync(
                        new PostMovedToSideThreadBlueprint($thread, $source, $own->pluck('id')->map(fn ($id) => (int) $id)->values()->all(), (int) $own->min('number')),
                        [$user]
                    );
                });
        } catch (Throwable $e) {
            // The move is done; a lost notification must not turn it into an
            // error that invites the moderator to try again.
            $this->logger->error('[side-threads] could not notify the authors of moved posts: '.$e->getMessage(), ['exception' => $e]);
        }
    }
}
