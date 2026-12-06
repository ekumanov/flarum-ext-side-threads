<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Ekumanov\SideThreads\Api;

use Carbon\Carbon;
use Ekumanov\SideThreads\Access\HiddenAuthors;
use Ekumanov\SideThreads\SideThreads;
use Flarum\Api\Context;
use Flarum\Api\Schema;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;

class UserResourceFields
{
    public function __construct(
        protected SettingsRepositoryInterface $settings
    ) {
    }

    public function __invoke(): array
    {
        $canEdit = fn (User $user, Context $context) => $context->getActor()->hasPermission(SideThreads::PERMISSION)
            && ! $context->getActor()->is($user);

        return [
            // Who learns that a member is side-threaded: the member himself
            // (his replies are visibly redirected anyway), staff who can set
            // it, and everyone only if the admin chose a public badge.
            Schema\Boolean::make('isSideThreaded')
                ->visible(fn (User $user, Context $context) => $context->getActor()->is($user)
                    || $context->getActor()->hasPermission(SideThreads::PERMISSION)
                    || (bool) $this->settings->get(SideThreads::SETTING_PUBLIC_BADGE))
                ->get(fn (User $user) => SideThreads::isSideThreaded($user))
                ->writable($canEdit)
                ->set(function (User $user, mixed $value) {
                    if ($value && $user->side_threaded_at === null) {
                        $user->side_threaded_at = Carbon::now();
                    } elseif (! $value) {
                        $user->side_threaded_at = null;
                    }

                    HiddenAuthors::flush();
                }),

            Schema\Boolean::make('canEditSideThreadMode')
                ->visible(fn (User $user, Context $context) => $context->getActor()->hasPermission(SideThreads::PERMISSION))
                ->get($canEdit),
        ];
    }
}
