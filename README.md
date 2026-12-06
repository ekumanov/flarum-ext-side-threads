# Side Threads

A Flarum 2 extension for a member who isn't bad enough to ban but keeps pulling discussions off course.

A moderator puts the member in **side-thread mode**. From then on, each reply he writes in someone else's discussion is saved in a separate discussion instead: his **side thread** of that discussion. Each discussion gets one side thread per member, and his later replies there go into the same one. The side threads sit under a tag you choose. Make it a hidden tag to keep them off All Discussions.

- **Members who ignore him** (with [fof/ignore-users](https://github.com/FriendsOfFlarum/ignore-users)) see the forum as if he weren't there:
  - none of his posts, old ones included;
  - none of his discussions or side threads;
  - no notifications from him;
  - no discussion bumped by his replies, because his replies are no longer in the discussion.

  Plain ignore only greys his posts out in the browser. This removes him on the server, for side-threaded members only.
- **Everyone else** can follow along:
  - The original discussion shows one small marker, "*X continued in a side thread*", that links to it. The marker never bumps the discussion. When others have posted since, his next reply moves the marker to the end, so there is still only one.
  - The side thread shows a "Side thread of: …" link back.
- **He** is told in the reply box that his replies go to his side thread, and he lands there after posting. It's not a shadow ban.

## In one discussion only

A moderator can also send a member's replies to a side thread in **one discussion only**: open the menu on one of the member's posts there and choose **Send X's replies here to a side thread**. His replies everywhere else stay where he writes them. **Let X reply here again** stops it; his side thread and its marker stay.

This only moves his future replies in that discussion. It doesn't hide him from the members who ignore him and shows no badge; both belong to side-thread mode, which also makes per-discussion flags unnecessary (the menu item is hidden while it's on).

## Details

- **Who sees a side thread:** only people who can see the discussion it came from, so a side thread of a restricted discussion stays restricted. Locking the original discussion also locks its side thread.
- **What he can't do to his side threads:** rename, re-tag, hide or delete them. Moderators still can.
- **Replies that stay where they are:** in private discussions, in discussions he started, and inside any side thread.
- **His new discussions:** optionally filed under the side-thread tag too (off by default).
- **The badge:** staff who can set side-thread mode, and the member himself, see it. A setting shows it to everyone.

## Setup

1. `composer require ekumanov/flarum-ext-side-threads` and enable the extension.
2. Create a tag for side threads, normally hidden, and choose it in the extension settings. Nothing is moved until you do.
3. Open a member's profile, then the moderation menu, and choose **Move replies to side threads**. Or flag him in one discussion from the menu on his post. Moderators can do both by default (permission: *Move members' replies to side threads*).

## Commands

- `php flarum side-threads:sweep` deletes empty side threads left behind by a reply that was rejected after its side thread was created (anti-spam, for example). It runs hourly through the scheduler.
- `php flarum side-threads:purge-markers` deletes every "continued in a side thread" marker. Run it before you uninstall: without the extension, Flarum no longer knows that post type. The side threads themselves stay, as ordinary discussions.

## Tests

```bash
DB_DRIVER=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=flarum_test DB_USERNAME=root DB_PASSWORD=… composer test:setup
DB_DRIVER=mysql … composer test
```

They run against Flarum 2.0 and 2.1.

## License

MIT
