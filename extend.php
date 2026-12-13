<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Ekumanov\SideThreads\Access\DiscussionPolicy;
use Ekumanov\SideThreads\Access\HiddenAuthors;
use Ekumanov\SideThreads\Access\ScopeDiscussionVisibility;
use Ekumanov\SideThreads\Access\ScopePostVisibility;
use Ekumanov\SideThreads\Api\DiscussionResourceFields;
use Ekumanov\SideThreads\Api\MoveToSideThreadEndpoint;
use Ekumanov\SideThreads\Api\RouteReplyToSideThread;
use Ekumanov\SideThreads\Api\SideThreadFlagEndpoint;
use Ekumanov\SideThreads\Api\UserResourceFields;
use Ekumanov\SideThreads\Console\PurgeMarkersCommand;
use Ekumanov\SideThreads\Console\SweepCommand;
use Ekumanov\SideThreads\Listener\CompleteSideThread;
use Ekumanov\SideThreads\Listener\DeleteSideThreadsWithSource;
use Ekumanov\SideThreads\Api\TagNewDiscussions;
use Ekumanov\SideThreads\Formatter\RefreshPostMentionNumbers;
use Ekumanov\SideThreads\Notification\DropForIgnorers;
use Ekumanov\SideThreads\Notification\PostMovedToSideThreadBlueprint;
use Ekumanov\SideThreads\Post\SideThreadStartedPost;
use Ekumanov\SideThreads\SideThreadMover;
use Ekumanov\SideThreads\SideThreads;
use Flarum\Api\Context;
use Flarum\Api\Schema;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Post\Event\Posted;
use Flarum\Post\Post;
use Flarum\User\User;
use FoF\IgnoreUsers\Event as IgnoreEvent;
use Illuminate\Console\Scheduling\Event as ScheduleEvent;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->css(__DIR__.'/resources/less/forum.less'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js'),

    new Extend\Locales(__DIR__.'/resources/locale'),

    (new Extend\Model(User::class))
        ->cast('side_threaded_at', 'datetime'),

    (new Extend\Model(Discussion::class))
        ->cast('side_thread_source_id', 'integer')
        ->cast('side_thread_user_id', 'integer')
        ->belongsTo('sideThreadSource', Discussion::class, 'side_thread_source_id')
        ->belongsTo('sideThreadUser', User::class, 'side_thread_user_id'),

    (new Extend\Post())
        ->type(SideThreadStartedPost::class),

    (new Extend\ApiResource(Resource\PostResource::class))
        ->field('discussion', RouteReplyToSideThread::class)
        ->fields(fn () => [
            // For moderators: this post was moved here and can go back.
            Schema\Boolean::make('canMoveBackFromSideThread')
                ->visible(fn (Post $post, Context $context) => $context->getActor()->hasPermission(SideThreads::PERMISSION))
                ->get(fn (Post $post) => resolve(SideThreadMover::class)->wasMoved($post)),
        ])
        ->endpoints(fn () => [MoveToSideThreadEndpoint::move(), MoveToSideThreadEndpoint::moveBack()]),

    (new Extend\ApiResource(Resource\DiscussionResource::class))
        ->fields(DiscussionResourceFields::class)
        ->endpoints(fn () => [SideThreadFlagEndpoint::make()])
        ->endpoint(Endpoint\Show::class, fn (Endpoint\Show $endpoint) => $endpoint->addDefaultInclude(['sideThreadSource']))
        ->endpoint(Endpoint\Create::class, fn (Endpoint\Create $endpoint) => $endpoint->after(
            fn ($context, $model) => resolve(TagNewDiscussions::class)($context, $model)
        )),

    (new Extend\ApiResource(Resource\UserResource::class))
        ->fields(UserResourceFields::class),

    (new Extend\ModelVisibility(Discussion::class))
        ->scope(ScopeDiscussionVisibility::class),

    (new Extend\ModelVisibility(Post::class))
        ->scope(ScopePostVisibility::class),

    (new Extend\Policy())
        ->modelPolicy(Discussion::class, DiscussionPolicy::class),

    (new Extend\Notification())
        ->type(PostMovedToSideThreadBlueprint::class, ['alert'])
        ->beforeSending(DropForIgnorers::class),

    (new Extend\Conditional())
        ->whenExtensionEnabled('flarum-mentions', fn () => [
            (new Extend\Formatter())->render(RefreshPostMentionNumbers::class),
        ]),

    (new Extend\Event())
        ->listen(Posted::class, CompleteSideThread::class)
        ->subscribe(DeleteSideThreadsWithSource::class)
        ->listen(IgnoreEvent\Ignoring::class, fn () => HiddenAuthors::flush())
        ->listen(IgnoreEvent\Unignoring::class, fn () => HiddenAuthors::flush()),

    (new Extend\Settings())
        // No tag by default: nothing is routed until an admin picks one.
        ->default(SideThreads::SETTING_TAG, '')
        ->default(SideThreads::SETTING_TAG_NEW_DISCUSSIONS, false)
        ->default(SideThreads::SETTING_PUBLIC_BADGE, false),

    (new Extend\Console())
        ->command(SweepCommand::class)
        ->command(PurgeMarkersCommand::class)
        ->schedule(SweepCommand::class, function (ScheduleEvent $event) {
            $event->hourly()->withoutOverlapping();
        }),
];
