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

## In one discussion only: moving posts

For a member who derails **one discussion**, a moderator works from the menu on his post there:

- **Start a side thread…** moves that post into a new side thread for him. The dialog also offers:
  - **Also send X's future replies here to the side thread**, ticked by default. His replies everywhere else stay where he writes them.
  - **Also move the replies to this post**: the posts in the discussion that quote or mention it.
- **Move to a side thread…** on anyone's post (once the discussion has a side thread) moves it into an existing one. Use it to tidy up the answers to him. The dialog lists the discussion's side threads to pick from (a new one for the author comes last) and preselects the one the post answers into (it quotes or mentions a post that is there), else the author's own, else the first.
- **Move back to the discussion**, on a moved post inside the side thread, puts it back in exactly the place it came from.
- **Let X reply here again** stops sending his replies to the side thread. His side thread and its marker stay.

Moderators see a line under the discussion title listing its side threads and who is side-threaded there.

What a move does:

- The discussion keeps a gap where each moved post was, so every other post keeps its number and links. The marker takes the first gap; when the move took the end of the discussion, it takes the last one instead, so new replies number after the gaps and Move back still finds its place.
- The side thread is ordered by date (it is renumbered when an older post arrives). Post mentions follow the post.
- The authors of moved posts are notified (members can turn this off in their notification settings).
- The first post of a discussion, private discussions and the discussion's own author (as the owner of a new side thread) are left out. So is a post whose author ignores a member in side-thread mode, because the author could no longer see it in his side thread.
- If a moved post's number was taken anyway (say, by a merge), Move back puts it at the end.

Per-discussion side threads don't hide him from the members who ignore him and show no badge; both belong to side-thread mode.

## Details

- **Who sees a side thread:** only people who can see the discussion it came from, so a side thread of a restricted discussion stays restricted. Locking the original discussion also locks its side thread.
- **What he can't do to his side threads:** rename, re-tag, hide or delete them. Moderators still can.
- **Replies that stay where they are:** in private discussions, in discussions he started, and inside any side thread.
- **His new discussions:** optionally filed under the side-thread tag too (off by default).
- **The badge:** staff who can set side-thread mode, and the member himself, see it. A setting shows it to everyone.

## Setup

1. `composer require ekumanov/flarum-ext-side-threads` and enable the extension.
2. Create a tag for side threads, normally hidden, and choose it in the extension settings. Nothing is moved until you do.
3. Open a member's profile, then the moderation menu, and choose **Move replies to side threads**. Or start a side thread for him in one discussion from the menu on his post. Moderators can do both by default (permission: *Move members' replies to side threads*).
4. If you use [ekumanov/flarum-ext-edge-cache](https://github.com/ekumanov/flarum-ext-edge-cache), update it too: it purges both discussions' cached pages when posts move.

## Deleting a member

Deleting a member's account keeps his side threads, like Flarum keeps his posts: other members' replies and the posts moderators moved there stay, and each side thread still follows its source's visibility. (Up to v1.2.2, deleting the member deleted his side threads with everything in them.)

## Commands

- `php flarum side-threads:sweep` deletes empty side threads left behind by a reply that was rejected after its side thread was created (anti-spam, for example). It runs hourly through the scheduler.
- `php flarum side-threads:purge-markers` deletes every "continued in a side thread" marker. Run it before you uninstall: without the extension, Flarum no longer knows that post type. The side threads themselves stay, as ordinary discussions.

## Tests

```bash
DB_DRIVER=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=flarum_test DB_USERNAME=root DB_PASSWORD=… composer test:setup
DB_DRIVER=mysql … composer test
```

They run against Flarum 2.0 and 2.1, on MySQL: `composer test:setup` without the `DB_*` variables falls back to SQLite, where foreign keys behave differently.

## License

MIT
