import app from 'flarum/forum/app';
import { extend, override } from 'flarum/common/extend';
import Model from 'flarum/common/Model';
import Discussion from 'flarum/common/models/Discussion';
import User from 'flarum/common/models/User';
import Post from 'flarum/common/models/Post';
import Badge from 'flarum/common/components/Badge';
import Button from 'flarum/common/components/Button';
import Link from 'flarum/common/components/Link';
import Icon from 'flarum/common/components/Icon';
import DiscussionHero from 'flarum/forum/components/DiscussionHero';
import UserControls from 'flarum/forum/utils/UserControls';
import PostControls from 'flarum/forum/utils/PostControls';
import extractText from 'flarum/common/utils/extractText';
import SideThreadStartedPost from './components/SideThreadStartedPost';
import MoveToSideThreadModal from './components/MoveToSideThreadModal';
import PostMovedToSideThreadNotification from './components/PostMovedToSideThreadNotification';
import { discussionIdLinkAttrs, discussionLinkAttrs } from './utils/discussionLink';

export { default as SideThreadStartedPost } from './components/SideThreadStartedPost';

const t = (key, params) => app.translator.trans(`ekumanov-side-threads.forum.${key}`, params);

app.initializers.add('ekumanov-side-threads', () => {
  app.postComponents.sideThreadStarted = SideThreadStartedPost;
  app.notificationComponents.postMovedToSideThread = PostMovedToSideThreadNotification;

  Discussion.prototype.isSideThread = Model.attribute('isSideThread');
  Discussion.prototype.sideThreadSource = Model.hasOne('sideThreadSource');
  Discussion.prototype.repliesGoToSideThread = Model.attribute('repliesGoToSideThread');
  Discussion.prototype.mySideThreadId = Model.attribute('mySideThreadId');
  Discussion.prototype.sideThreadOverview = Model.attribute('sideThreadOverview');
  Post.prototype.canMoveBackFromSideThread = Model.attribute('canMoveBackFromSideThread');

  User.prototype.isSideThreaded = Model.attribute('isSideThreaded');
  User.prototype.canEditSideThreadMode = Model.attribute('canEditSideThreadMode');

  // Side threads carry a badge wherever discussions are listed or shown.
  extend(Discussion.prototype, 'badges', function (items) {
    if (this.isSideThread()) {
      items.add('sideThread', <Badge type="sideThread" icon="fas fa-code-branch" label={extractText(t('badge.side_thread'))} />, 5);
    }
  });

  // The server sends `isSideThreaded` only to staff, to the member himself,
  // and to everyone when the admin chose a public badge.
  extend(User.prototype, 'badges', function (items) {
    if (this.isSideThreaded()) {
      items.add('sideThreaded', <Badge type="sideThreaded" icon="fas fa-code-branch" label={extractText(t('badge.side_threaded'))} />, 5);
    }
  });

  // For moderators, under the title: who is side-threaded here and where the
  // side threads are. The server sends the overview only to them.
  extend(DiscussionHero.prototype, 'items', function (items) {
    const overview = this.attrs.discussion.sideThreadOverview?.();
    if (!overview || (!overview.threads.length && !overview.flagged.length)) return;

    // One chip per member, wrapping: a sentence with commas breaks badly
    // on a phone. A chip with a side thread links to it (a big tap target).
    const flaggedIds = overview.flagged.map((member) => member.id);
    const chips = overview.threads.map((thread) => {
      // A deleted member's side thread stays; the server sends no name for him.
      const name = thread.name || extractText(app.translator.trans('core.lib.username.deleted_text'));
      const state = thread.global ? 'everywhere' : flaggedIds.includes(thread.userId) ? 'replies_go_there' : null;

      return (
        <Link
          className="SideThreadOverview-chip"
          {...discussionIdLinkAttrs(thread.id)}
          title={extractText(t(state ? `overview.${state}_help` : 'overview.thread_help', { username: name }))}
        >
          <strong>{name}</strong> · {t('overview.thread_detail', { count: thread.comments })}
          {state ? <> · {t(`overview.${state}`)}</> : null}
        </Link>
      );
    });

    overview.flagged
      .filter((member) => !overview.threads.some((thread) => thread.userId === member.id))
      .forEach((member) =>
        chips.push(
          <span className="SideThreadOverview-chip" title={extractText(t('overview.waiting_help', { username: member.name }))}>
            <strong>{member.name}</strong> · {t('overview.waiting')}
          </span>
        )
      );

    items.add(
      'sideThreadOverview',
      <div className="SideThreadOverview">
        <span className="SideThreadOverview-label">
          <Icon name="fas fa-code-branch" /> {t('overview.label')}
        </span>
        {chips}
      </div>,
      -10
    );
  });

  // "Side thread of: <source>" under the side thread's title.
  extend(DiscussionHero.prototype, 'items', function (items) {
    const discussion = this.attrs.discussion;

    if (!discussion.isSideThread()) return;

    const source = discussion.sideThreadSource();

    items.add(
      'sideThreadSource',
      <div className="SideThreadHero">
        <Icon name="fas fa-code-branch" />{' '}
        {source
          ? t('hero.side_thread_of', { source: <Link {...discussionLinkAttrs(source)}>{source.title()}</Link> })
          : t('hero.side_thread_orphan')}
      </div>,
      -10
    );
  });

  extend(UserControls, 'moderationControls', function (items, user) {
    if (!user.canEditSideThreadMode()) return;

    const on = !!user.isSideThreaded();

    items.add(
      'sideThreadMode',
      <Button
        icon="fas fa-code-branch"
        title={extractText(t(on ? 'user_controls.disable_help' : 'user_controls.enable_help'))}
        onclick={() => {
          const question = t(on ? 'user_controls.disable_confirm' : 'user_controls.enable_confirm', { username: user.displayName() });
          if (!confirm(extractText(question))) return;

          user.save({ isSideThreaded: !on }).then(() => m.redraw());
        }}
      >
        {t(on ? 'user_controls.disable_button' : 'user_controls.enable_button')}
      </Button>
    );
  });

  // Moderators' post menu: move a post into a side thread of its discussion,
  // move a moved post back, and stop sending a member's replies here to his
  // side thread. The server sends the overview and canMoveBackFromSideThread
  // only to staff who may do this, and checks everything again on write.
  extend(PostControls, 'moderationControls', function (items, post) {
    if (post.contentType() !== 'comment') return;

    const discussion = post.discussion();
    if (!discussion) return;

    const reloadStream = (number) => {
      // Fetch the discussion again (its post ids changed) and reload the
      // stream around where the post was.
      app.store.find('discussions', discussion.id()).then(() => {
        const stream = app.current.get('stream');
        if (stream) stream.goToNumber(number, true);
        m.redraw();
      });
    };

    if (post.canMoveBackFromSideThread?.()) {
      items.add(
        'sideThreadMoveBack',
        <Button
          icon="fas fa-undo"
          onclick={() => {
            if (!confirm(extractText(t('post_controls.move_back_confirm')))) return;

            app
              .request({
                method: 'DELETE',
                url: `${app.forum.attribute('apiUrl')}/posts/${post.id()}/side-thread`,
              })
              .then((response) => {
                const { discussionId, number } = response.meta;
                m.route.set(app.route('discussion.near', { id: discussionId, near: number }));
              });
          }}
        >
          {t('post_controls.move_back_button')}
        </Button>
      );
    }

    const overview = discussion.sideThreadOverview?.();
    if (!overview) return;

    const user = post.user();
    const isFirstPost = discussion.data.relationships?.firstPost?.data?.id === post.id();
    const discussionAuthorId = discussion.data.relationships?.user?.data?.id;
    const userId = user ? Number(user.id()) : null;
    const canStart = user && user.id() !== discussionAuthorId;

    if (!isFirstPost && (overview.threads.length || canStart)) {
      items.add(
        'sideThreadMove',
        <Button
          icon="fas fa-code-branch"
          onclick={() =>
            app.modal.show(MoveToSideThreadModal, {
              post,
              discussion,
              onmoved: (meta) => {
                app.alerts.show({ type: 'success' }, t('move_modal.moved', { count: meta.movedPostIds.length }));
                reloadStream(post.number());
              },
            })
          }
        >
          {t(overview.threads.length ? 'post_controls.move_button' : 'post_controls.start_button')}
        </Button>
      );
    }

    if (user && overview.flagged.some((member) => member.id === userId)) {
      const username = user.displayName();

      items.add(
        'sideThreadUnflag',
        <Button
          icon="fas fa-reply"
          onclick={() => {
            if (!confirm(extractText(t('post_controls.unflag_confirm', { username })))) return;

            app
              .request({
                method: 'POST',
                url: `${app.forum.attribute('apiUrl')}/discussions/${discussion.id()}/side-thread-flags`,
                body: { userId, flagged: false },
              })
              .then((response) => {
                discussion.pushAttributes({ sideThreadOverview: response.meta.sideThreadOverview });
                // Posts redraw only when their post or author is fresher
                // (SubtreeRetainer): refresh the author so every one of his
                // posts here drops the menu item.
                user.freshness = new Date();
                m.redraw();
              });
          }}
        >
          {t('post_controls.unflag_button', { username })}
        </Button>
      );
    }
  });

  // flarum/realtime (optional, not a dependency) announces "X is typing…" by
  // having the typist's browser trigger `client-typing` on the discussion's
  // `private-typing=<id>` channel; the server fans it out (named, anonymised,
  // to the `private-typingIdentified` channel) and derives the discussion-list
  // dot from it. When this member's reply will be rerouted to his side thread,
  // that announcement would reach his ignorers and point at a reply that never
  // appears there, so his browser must not send it at all.
  //
  // We can't import pusher-js or realtime's modules, so the guard goes on the
  // prototype owning `trigger`, reached through any channel realtime has
  // subscribed. One patch covers every channel instance, including those of a
  // fresh Pusher after realtime's forced reconnect. The check runs per event and
  // reads the discussion from the channel name, so it never depends on page
  // state or on whether realtime's initializer ran before ours.
  const guardTypingTrigger = () => {
    const channels = app.websocket_channels;
    if (!channels) return; // realtime not installed, or not mounted yet

    const channel = Object.values(channels)
      .flat()
      .find((c) => c && typeof c.trigger === 'function');
    if (!channel) return;

    let proto = Object.getPrototypeOf(channel);
    while (proto && !Object.prototype.hasOwnProperty.call(proto, 'trigger')) proto = Object.getPrototypeOf(proto);
    if (!proto || proto.trigger.sideThreadsGuarded) return;

    const original = proto.trigger;

    proto.trigger = function (event, data) {
      if (event === 'client-typing') {
        const id = /^private-typing(?:Identified)?=(\d+)$/.exec(this.name || '')?.[1];
        const discussion = id && app.store.getById('discussions', id);

        if (discussion?.repliesGoToSideThread?.()) return false;
      }

      return original.call(this, event, data);
    };
    proto.trigger.sideThreadsGuarded = true;
  };

  // Realtime subscribes the discussion channel in PostStream's view and only
  // starts emitting once the reply composer is open, so the hooks below always
  // run before the first emit. oncreate/onupdate run after every extension's
  // view extender, whichever order the initializers ran in.
  extend('flarum/forum/components/PostStream', 'oncreate', guardTypingTrigger);
  extend('flarum/forum/components/PostStream', 'onupdate', guardTypingTrigger);

  // The notification preferences grid lives on the lazily loaded settings page.
  flarum.reg.onLoad('core', 'forum/components/NotificationGrid', (module) => {
    const NotificationGrid = module?.default ?? module;

    extend(NotificationGrid.prototype, 'notificationTypes', function (items) {
      items.add('postMovedToSideThread', {
        name: 'postMovedToSideThread',
        icon: 'fas fa-code-branch',
        label: t('settings.notify_post_moved_label'),
      });
    });
  });

  // ReplyComposer is a lazy chunk in Flarum 2: a top-level import would pull
  // it into this bundle. Patch it when it arrives.
  flarum.reg.onLoad('core', 'forum/components/ReplyComposer', (module) => {
    const ReplyComposer = module?.default ?? module;

    // Tell the member, in the composer, where this reply will go.
    extend(ReplyComposer.prototype, 'headerItems', function (items) {
      if (!this.attrs.discussion?.repliesGoToSideThread?.()) return;

      items.add(
        'sideThreadNotice',
        <div className="SideThreadComposerNotice">
          <Icon name="fas fa-code-branch" /> {t('composer.notice')}
        </div>,
        -10
      );
    });

    // The server answers with the post in the side thread; core would scroll
    // the source's stream to a post number that isn't there. Go to the post.
    override(ReplyComposer.prototype, 'onsubmit', function (original) {
      if (!this.attrs.discussion?.repliesGoToSideThread?.()) return original();

      this.loading = true;
      m.redraw();

      app.store
        .createRecord('posts')
        .save(this.data())
        .then((post) => {
          this.composer.hide();
          m.route.set(app.route.post(post));
        }, this.loaded.bind(this));
    });
  });
});
