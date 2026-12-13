import app from 'flarum/forum/app';
import Notification from 'flarum/forum/components/Notification';

/**
 * "Your post in <source> was moved to a side thread." Opens the side thread
 * at the first moved post.
 */
export default class PostMovedToSideThreadNotification extends Notification {
  icon() {
    return 'fas fa-code-branch';
  }

  href() {
    const notification = this.attrs.notification;
    const thread = notification.subject();
    const number = notification.content()?.number;

    return thread ? app.route.discussion(thread, number) : app.route('index');
  }

  content() {
    const data = this.attrs.notification.content() || {};

    return app.translator.trans('ekumanov-side-threads.forum.notifications.post_moved_text', {
      count: data.count || 1,
      source: data.sourceTitle || '',
    });
  }

  excerpt() {
    return null;
  }
}
