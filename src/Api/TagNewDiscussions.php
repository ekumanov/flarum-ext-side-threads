<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Api;

use Ekumanov\SideThreads\SideThreads;
use Flarum\Discussion\Discussion;
use Flarum\Api\Context;
use Flarum\Settings\SettingsRepositoryInterface;

/**
 * Optional (off by default): a side-threaded member's new discussions also get
 * the destination tag. Whoever ignores him never sees them either way; this
 * decides whether everyone else meets them on the discussion list.
 *
 * An after-hook of the create endpoint, not a Saving or Started listener:
 * flarum/tags writes the tag list it was sent (sync) while the discussion and
 * its first post are being saved, which drops a tag added any earlier.
 */
class TagNewDiscussions
{
    public function __construct(
        protected SideThreads $sideThreads,
        protected SettingsRepositoryInterface $settings
    ) {
    }

    public function __invoke(Context $context, mixed $discussion): mixed
    {
        if (! $discussion instanceof Discussion) {
            return $discussion;
        }

        if (
            SideThreads::isSideThread($discussion)
            || $discussion->is_private
            || ! SideThreads::isSideThreaded($discussion->user)
            || ! $this->settings->get(SideThreads::SETTING_TAG_NEW_DISCUSSIONS)
            || ! ($tag = $this->sideThreads->tag())
            || $discussion->tags()->where('tags.id', $tag->id)->exists()
        ) {
            return $discussion;
        }

        $discussion->tags()->attach($tag->id);
        $discussion->unsetRelation('tags');

        // flarum/tags counts a new discussion in its tags on Started too, and
        // may already have done so without this one: recount it here.
        $tag->discussion_count = Discussion::query()
            ->join('discussion_tag', 'discussion_tag.discussion_id', '=', 'discussions.id')
            ->where('discussion_tag.tag_id', $tag->id)
            ->where('discussions.is_private', false)
            ->whereNull('discussions.hidden_at')
            ->count();
        $tag->refreshLastPostedDiscussion();
        $tag->save();

        return $discussion;
    }
}
