# Polls

A poll is a post that asks members a question and lets them choose from a short list of answers, then shows live results as votes come in. Members create a poll right inside the post composer, vote with one tap, and watch the percentages update in place.

![A poll post with its question, options and live vote results](../images/post-poll.webp)

![A poll card showing the question, options as result bars with percentages, and the total vote count](../images/poll-card.webp)

![The BuddyNext Settings > Features tab, where the "Polls" feature toggle turns the poll composer on or off](../images/admin-features.webp)

## Why use it

A poll is the lowest-effort way for a member to take part in your community. Writing a comment takes thought; tapping an option takes a second. That low bar is exactly why polls drive engagement: people who would never write a reply will happily vote, and every vote is a small signal that pulls them back to see the result.

For an owner, polls turn the feed into a two-way channel. Use one to settle a decision (which feature should we build next, what time works for the next meetup), to spark a friendly debate, or just to give quiet members an easy way in. Because results update live, a poll keeps people returning to the same post over a day or two, which lifts time-on-site and gives the post far more reach than a plain text update.

## How it works (for members)

### Create a poll

1. Open the post composer at the top of the feed and write your **question** in the main field. The question is required, like the text on any post.
2. Select the **Poll** tool. One boxed **Poll** panel opens under the question.

![The Poll panel in the composer with two options, Add option, and the Ends in choices](../images/composer-poll-panel.webp)

3. Fill in the first two options. Select **Add option** for more, up to five. A poll needs at least two filled-in options.
4. Choose **Ends in**: **No end**, **1 day**, **3 days** (the default), **1 week** or **Pick date**. Under the choices the panel says when voting stops, in your site's time zone, for example "Members can vote until Tue, Dec 8, 5:17 AM, site time". **Pick date** opens a date and time field; the time must be in the future and cannot be before the post's own publish time.
5. Select **Post**. The poll appears in the feed as a card showing the question and its options.

To drop the poll, select the **x** on the panel. A post is a poll, an announcement or a document, never two: if you open another while the poll is in use, the composer asks before it replaces one. See [Post Composer](02-post-composer.md#one-tool-at-a-time).

> **Note:** A poll needs at least two options and offers up to five. The composer will not let you post a poll with fewer than two filled-in options.

### Vote

Tap any option on the poll card to cast your vote. The card immediately switches to its results view, showing the percentage for each option, a fill bar, and the total number of votes. You get one vote per poll.

### Switch or remove your vote

You are not locked into your first choice. Tap a different option to move your vote to it, or tap the option you already chose to remove your vote entirely. The percentages and totals re-calculate each time. There is always exactly one vote per person, so switching never inflates the count.


## Setting it up (for owners)

Polls are on by default. There is a single setting that controls whether members can attach a poll to a post.

| Setting | What it does | Default |
|---------|--------------|---------|
| Polls (BuddyNext > Settings > Features) | Lets members attach a poll to their posts. Turn it off to remove the poll tool from the composer for everyone. | On |

When the setting is off, the poll tool no longer appears in the composer and members post only regular text, link, and photo updates.

## Good to know

- **Minimum two options, up to five.** The panel starts with two fields and **Add option** adds up to three more, so a poll carries between two and five choices. This keeps polls quick to read and quick to answer.
- **One vote per person.** Each member can hold one vote on a poll at a time. They can switch it to another option or remove it, but they cannot stack multiple votes.
- **The question is required.** A poll posts as a normal feed post whose text is the question, so an empty question is not allowed.
- **Results are live.** There is no "submit" step and no waiting. The moment a vote lands, every viewer's card reflects the new totals on their next view.
- **Optional closing date.** A poll can carry a closing date and time, set with the **Ends in** choices. Once that time passes, the poll stops accepting votes and the card shows a "Poll closed" state; the results stay visible. A past or invalid end time, or one before the post's scheduled publish time, is refused with a message. Choose **No end** and the poll stays open and votable for as long as the post exists.
- **A new poll shows no empty results.** Until someone votes, the card reads "Be the first to vote" instead of 0% bars and 0 votes.

## Related

- [Post Composer](02-post-composer.md) - where a poll is created
- [Activity Feed](01-activity-feed.md) - where the poll card and live results appear
- [Reactions](04-reactions.md) - the other low-effort way members engage with a post
