import app from 'flarum/forum/app';
import { extend, override } from 'flarum/common/extend';
import Model from 'flarum/common/Model';
import Discussion from 'flarum/common/models/Discussion';
import User from 'flarum/common/models/User';
import Badge from 'flarum/common/components/Badge';
import Button from 'flarum/common/components/Button';
import Link from 'flarum/common/components/Link';
import Icon from 'flarum/common/components/Icon';
import DiscussionHero from 'flarum/forum/components/DiscussionHero';
import UserControls from 'flarum/forum/utils/UserControls';
import PostControls from 'flarum/forum/utils/PostControls';
import extractText from 'flarum/common/utils/extractText';
import SideThreadStartedPost from './components/SideThreadStartedPost';

export { default as SideThreadStartedPost } from './components/SideThreadStartedPost';

const t = (key, params) => app.translator.trans(`ekumanov-side-threads.forum.${key}`, params);

app.initializers.add('ekumanov-side-threads', () => {
  app.postComponents.sideThreadStarted = SideThreadStartedPost;

  Discussion.prototype.isSideThread = Model.attribute('isSideThread');
  Discussion.prototype.sideThreadSource = Model.hasOne('sideThreadSource');
  Discussion.prototype.repliesGoToSideThread = Model.attribute('repliesGoToSideThread');
  Discussion.prototype.mySideThreadId = Model.attribute('mySideThreadId');
  Discussion.prototype.sideThreadFlaggedUserIds = Model.attribute('sideThreadFlaggedUserIds');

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
          ? t('hero.side_thread_of', { source: <Link href={app.route.discussion(source)}>{source.title()}</Link> })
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

  // Per-discussion flag, from the post menu on the member's own posts. The
  // server sends `sideThreadFlaggedUserIds` only to staff who may set it, and
  // only where flags apply (null on private discussions and side threads, or
  // with no destination tag); it checks everything again on write.
  extend(PostControls, 'moderationControls', function (items, post) {
    const discussion = post.discussion();
    const flaggedIds = discussion?.sideThreadFlaggedUserIds?.();
    const user = post.user();

    if (!Array.isArray(flaggedIds) || !user || post.contentType() !== 'comment') return;
    if (user === app.session.user || user.isSideThreaded()) return;
    if (discussion.data.relationships?.user?.data?.id === user.id()) return;

    const userId = Number(user.id());
    const flagged = flaggedIds.includes(userId);
    const username = user.displayName();

    items.add(
      'sideThreadFlag',
      <Button
        icon="fas fa-code-branch"
        onclick={() => {
          if (!confirm(extractText(t(flagged ? 'post_controls.unflag_confirm' : 'post_controls.flag_confirm', { username })))) return;

          app
            .request({
              method: 'POST',
              url: `${app.forum.attribute('apiUrl')}/discussions/${discussion.id()}/side-thread-flags`,
              body: { userId, flagged: !flagged },
            })
            .then((response) => {
              discussion.pushAttributes({ sideThreadFlaggedUserIds: response.meta.sideThreadFlaggedUserIds });
              // Posts redraw only when their post or author is fresher
              // (SubtreeRetainer): refresh the author so every one of his
              // posts here shows the flipped menu item.
              user.freshness = new Date();
              m.redraw();
            });
        }}
      >
        {t(flagged ? 'post_controls.unflag_button' : 'post_controls.flag_button', { username })}
      </Button>
    );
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
