import app from 'flarum/forum/app';

/**
 * Where a plain link to a discussion should land: the first unread post, the
 * same rule core's discussion list uses.
 */
export function unreadPostNumber(discussion) {
  return Math.min(discussion.lastPostNumber() ?? 0, (discussion.lastReadPostNumber() || 0) + 1);
}

/** Link attrs for a discussion model already in the store. */
export function discussionLinkAttrs(discussion) {
  return { href: app.route.discussion(discussion, unreadPostNumber(discussion)) };
}

/**
 * Link attrs for a discussion we know only by id (overview chips, the marker
 * post). The href opens it at the top, which is what a new tab gets; a plain
 * click asks the API for just the two read counters, then routes to the first
 * unread post.
 */
export function discussionIdLinkAttrs(id) {
  return {
    href: app.route('discussion', { id }),
    onclick(e) {
      if (!app.session.user || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || e.button) return;

      e.preventDefault();
      e.stopPropagation();

      const go = (near) => m.route.set(near > 1 ? app.route('discussion.near', { id, near }) : app.route('discussion', { id }));
      const known = app.store.getById('discussions', String(id));

      if (known && known.lastReadPostNumber() !== undefined) return go(unreadPostNumber(known));

      app
        .request({
          method: 'GET',
          url: `${app.forum.attribute('apiUrl')}/discussions/${id}`,
          params: { fields: { discussions: 'lastPostNumber,lastReadPostNumber' }, include: '' },
        })
        .then(
          ({ data }) => go(Math.min(data.attributes.lastPostNumber ?? 0, (data.attributes.lastReadPostNumber || 0) + 1)),
          () => go(1)
        );
    },
  };
}
