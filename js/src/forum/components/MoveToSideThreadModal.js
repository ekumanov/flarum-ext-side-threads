import app from 'flarum/forum/app';
import FormModal from 'flarum/common/components/FormModal';
import Button from 'flarum/common/components/Button';
import Switch from 'flarum/common/components/Switch';
import Stream from 'flarum/common/utils/Stream';

const t = (key, params) => app.translator.trans(`ekumanov-side-threads.forum.move_modal.${key}`, params);

/**
 * Move a post (and, on request, the replies to it) into a side thread of its
 * discussion: the author's own (started if needed) or another member's.
 * The server checks everything again.
 */
export default class MoveToSideThreadModal extends FormModal {
  oninit(vnode) {
    super.oninit(vnode);

    this.post = this.attrs.post;
    this.discussion = this.attrs.discussion;
    this.overview = this.discussion.sideThreadOverview() || { flagged: [], threads: [] };
    this.author = this.post.user() || null;
    this.authorId = this.author ? Number(this.author.id()) : null;

    this.options = this.targetOptions();

    const initial = this.defaultOption();
    this.target = Stream(initial?.value);
    this.withReplies = Stream(false);
    this.flag = Stream(initial?.value === 'new');
  }

  className() {
    return 'MoveToSideThreadModal Modal--small';
  }

  title() {
    return t('title');
  }

  /**
   * The author's side thread here (existing, or a new one unless he started
   * the discussion), then everyone else's.
   */
  targetOptions() {
    const options = [];
    const discussionAuthorId = Number(this.discussion.data.relationships?.user?.data?.id);
    const ownThread = this.overview.threads.find((thread) => thread.userId === this.authorId);

    if (ownThread) {
      options.push({ value: ownThread.id, userId: ownThread.userId, label: t('target_existing', { username: ownThread.name, count: ownThread.comments }) });
    } else if (this.author && this.authorId !== discussionAuthorId) {
      options.push({ value: 'new', userId: this.authorId, label: t('target_new', { username: this.author.displayName() }) });
    }

    this.overview.threads
      .filter((thread) => thread !== ownThread)
      .forEach((thread) => options.push({ value: thread.id, userId: thread.userId, label: t('target_existing', { username: thread.name, count: thread.comments }) }));

    return options;
  }

  /**
   * What the moderator most likely wants:
   * 1. the side thread this post answers into (it quotes or mentions a post
   *    that now lives there: a reply to his side-threaded posts);
   * 2. the author's own side thread here;
   * 3. the only side thread of the discussion, for an author who has none
   *    (tidying up the answers to him);
   * 4. a new side thread for the author.
   */
  defaultOption() {
    const threadIds = this.mentionedDiscussionIds();
    const byValue = (value) => this.options.find((o) => o.value === value);

    return (
      this.options.find((o) => o.value !== 'new' && threadIds.includes(o.value)) ||
      this.options.find((o) => o.value !== 'new' && o.userId === this.authorId) ||
      (this.overview.threads.length === 1 ? byValue(this.overview.threads[0].id) : null) ||
      byValue('new') ||
      this.options[0]
    );
  }

  /**
   * Discussion ids the post's mentions link to. Core refreshes a mention's
   * discussion on render, so a mention of a moved post links into its side
   * thread.
   */
  mentionedDiscussionIds() {
    const html = this.post.contentHtml?.() || '';
    if (!html.includes('PostMention')) return [];

    const doc = new DOMParser().parseFromString(html, 'text/html');

    return [...doc.querySelectorAll('a.PostMention')]
      .map((a) => /\/d\/(\d+)/.exec(a.getAttribute('href') || '')?.[1])
      .filter(Boolean)
      .map(Number);
  }

  selected() {
    return this.options.find((o) => o.value === this.target());
  }

  /**
   * The flag only makes sense for the author's own side thread, and not when
   * he is already flagged here or side-threaded everywhere.
   */
  canFlag() {
    const option = this.selected();
    if (!option || option.userId !== this.authorId || !this.author) return false;
    if (this.author.isSideThreaded?.()) return false;
    if (this.overview.threads.some((thread) => thread.userId === this.authorId && thread.global)) return false;

    return !this.overview.flagged.some((member) => member.id === this.authorId);
  }

  hasReplies() {
    const mentionedBy = this.post.mentionedBy?.();

    return Array.isArray(mentionedBy) && mentionedBy.length > 0;
  }

  content() {
    if (!this.options.length) {
      return <div className="Modal-body">{t('no_target')}</div>;
    }

    return (
      <div className="Modal-body">
        <div className="Form">
          <div className="Form-group">
            <label>{t('target_label')}</label>
            {this.options.map((option) => (
              <label className={'MoveToSideThreadModal-option' + (this.target() === option.value ? ' MoveToSideThreadModal-option--selected' : '')}>
                <input
                  type="radio"
                  name="sideThreadTarget"
                  checked={this.target() === option.value}
                  onchange={() => {
                    this.target(option.value);
                    this.flag(option.value === 'new');
                  }}
                />
                <span>{option.label}</span>
              </label>
            ))}
          </div>

          {this.hasReplies() ? (
            <div className="Form-group">
              <Switch state={this.withReplies()} onchange={this.withReplies}>
                {t('with_replies')}
              </Switch>
            </div>
          ) : null}

          {this.canFlag() ? (
            <div className="Form-group">
              <Switch state={this.flag()} onchange={this.flag}>
                {t('flag', { username: this.author.displayName() })}
              </Switch>
            </div>
          ) : null}

          <p className="helpText">{t('help')}</p>

          <div className="Form-group">
            <Button className="Button Button--primary Button--block" type="submit" loading={this.loading}>
              {t('submit')}
            </Button>
          </div>
        </div>
      </div>
    );
  }

  onsubmit(e) {
    e.preventDefault();
    if (!this.selected()) return;

    this.loading = true;

    app
      .request({
        method: 'POST',
        url: `${app.forum.attribute('apiUrl')}/posts/${this.post.id()}/side-thread`,
        body: {
          target: this.target() === 'new' ? 'new' : Number(this.target()),
          flag: this.canFlag() && !!this.flag(),
          withReplies: this.hasReplies() && !!this.withReplies(),
        },
      })
      .then((response) => {
        this.hide();
        this.attrs.onmoved?.(response.meta);
      })
      .catch(() => {
        this.loading = false;
        m.redraw();
      });
  }
}
