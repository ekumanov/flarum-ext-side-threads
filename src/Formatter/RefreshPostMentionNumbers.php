<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Formatter;

use Flarum\Post\Post;
use s9e\TextFormatter\Renderer;
use s9e\TextFormatter\Utils;

/**
 * A post mention stores the mentioned post's number as it was when written.
 * flarum/mentions refreshes the discussion on render but not the number, so a
 * mention of a post since moved to (or back from) a side thread would link to
 * the wrong place. Refresh the number from the post itself. (fof/move-posts
 * does the same; running both is harmless.)
 */
class RefreshPostMentionNumbers
{
    public function __invoke(Renderer $renderer, mixed $context, string $xml): string
    {
        if (! $context instanceof Post || ! str_contains($xml, '<POSTMENTION')) {
            return $xml;
        }

        return Utils::replaceAttributes($xml, 'POSTMENTION', function (array $attributes) use ($context) {
            $mentioned = $context->mentionsPosts?->find($attributes['id'] ?? null);

            if ($mentioned) {
                $attributes['number'] = $mentioned->number;
            }

            return $attributes;
        });
    }
}
