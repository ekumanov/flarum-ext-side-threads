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
