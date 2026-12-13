import app from 'flarum/forum/app';
import EventPost from 'flarum/forum/components/EventPost';
import Link from 'flarum/common/components/Link';
import { discussionIdLinkAttrs } from '../utils/discussionLink';

/**
 * The marker in a source discussion: "X continued in a side thread".
 * Only a link: the side thread's own page says the rest.
 */
export default class SideThreadStartedPost extends EventPost {
  icon() {
    return 'fas fa-code-branch';
  }

  descriptionKey() {
    return 'ekumanov-side-threads.forum.post_stream.side_thread_started_text';
  }

  descriptionData() {
    const threadId = this.attrs.post.content()?.threadId;

    return {
      link: (
        <Link className="SideThreadStartedPost-link" {...discussionIdLinkAttrs(threadId)}>
          {app.translator.trans('ekumanov-side-threads.forum.post_stream.side_thread_link')}
        </Link>
      ),
    };
  }
}
