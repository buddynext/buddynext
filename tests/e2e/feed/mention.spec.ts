import { test, expect } from '../_fixtures/auth.fixture';
import { sel, urls } from '../_fixtures/selectors';
import { resolveOtherMemberSlug } from '../_fixtures/precondition';
import {
    readRestNonce,
    postIdOfCard,
    deletePostRest,
    openMemberSession,
    restGet,
    restPost,
    type MemberSession,
} from '../_fixtures/feed-wave1.helpers';
import { wp } from '../_fixtures/wp';

type Notif = { id: number; type: string; sender_id: number | null; object_id: number | null };
type NotifResponse = { items?: Notif[] };

/**
 * J-502 @mention in a post (B1).
 *
 * Written from the member's promise: "when I @mention someone, my post links to
 * their profile AND they are told about it." The coverage matrix had @mention
 * MISSING. The strong, non-fakeable effect here is the RECIPIENT's side: the
 * post body linkifies ANY @word (so the anchor alone proves nothing about the
 * member), but the bn.mention NOTIFICATION only fires when Handle::resolve()
 * finds a real member and mention privacy allows it. So this asserts both:
 *   1. the reloaded card renders a `.bn-mention` anchor to /members/{slug}/, and
 *   2. that member — read from her OWN logged-in session over REST — has a NEW
 *      bn.mention notification from the author that was not there before.
 *
 * The composer has no typeahead popover (verified in source: it only supports a
 * `?mention=` prefill), so the member action is typing "@handle" into the
 * composer and posting — which is exactly how a mention is authored today.
 *
 * Covers: cap-mention-another-member-with-and-notify-them
 * Roles: admin, member
 */
test.describe('feed / @mention', () => {
    test.use({ serviceWorkers: 'block' }); // the faked answers have to pass through page.route()
    const mentionAnchor = 'a.bn-mention';

    test('J-502 mentioning a member links their profile and notifies them', async ({ authenticatedPage: page, browser }) => {
        // Resolve a real OTHER member to mention (self-mentions never notify).
        const target = await resolveOtherMemberSlug(page, 'varundubey');
        expect(target, 'need at least one other member to mention').toBeTruthy();
        const handle = target as string;

        let recipient: MemberSession | null = null;
        let createdId = 0;
        let authorNonce = '';

        try {
            // Recipient baseline: the bn.mention notifications she already has.
            recipient = await openMemberSession(browser, handle);
            const recipientId = await recipient.page.evaluate(() => {
                const el = document.querySelector('[data-wp-interactive="buddynext/post-composer"]');
                try { return el ? Number(JSON.parse(el.getAttribute('data-wp-context') ?? '{}').userId) || 0 : 0; } catch { return 0; }
            });
            const before = await restGet<NotifResponse>(recipient.request, recipient.nonce, '/me/notifications?per_page=50');
            expect(before.status).toBe(200);
            const beforeMentionIds = new Set(
                (before.body.items ?? []).filter((n) => n.type === 'bn.mention').map((n) => n.id)
            );

            // Author the mention post through the composer (the real member action).
            const stamp = Date.now().toString().slice(-6);
            const body = `hey @${handle} take a look at this view ${stamp}`;
            await page.goto(urls.feed);
            await expect(page.locator(sel.composer).first()).toBeVisible();
            authorNonce = await readRestNonce(page);
            await page.locator(sel.composerTextarea).first().fill(body);
            await page.locator(sel.composerSubmit).first().click();
            await expect(page.locator(sel.postCard).filter({ hasText: stamp }).first()).toBeVisible({ timeout: 10_000 });

            // Reload; the persisted card renders a mention anchor to the profile.
            await page.goto(urls.feed);
            const card = page.locator(sel.postCard).filter({ hasText: stamp }).first();
            await expect(card).toBeVisible({ timeout: 10_000 });
            createdId = await postIdOfCard(page, stamp);
            const anchor = card.locator(mentionAnchor).filter({ hasText: `@${handle}` }).first();
            await expect(anchor).toBeVisible();
            await expect(anchor).toHaveAttribute('href', new RegExp(`/members/${handle}/?$|/${handle}/?$`));

            // EFFECT: the stored post keeps the @handle, and the post route serves it to the
            // mentioned member, linked, in her own session.
            expect(createdId, 'resolved server post id').toBeGreaterThan(0);
            const stored = await restGet<{ content?: string; content_html?: string }>(
                recipient.request,
                recipient.nonce,
                `/posts/${createdId}`
            );
            expect(stored.status, 'recipient GET /posts/{id}').toBe(200);
            expect(stored.body.content ?? '', 'stored body').toContain(`@${handle}`);
            expect(stored.body.content_html ?? '', 'served body links the mention').toContain(`class="bn-mention">@${handle}</a>`);

            // Recipient side (server truth): a NEW bn.mention from the author lands.
            // Poll briefly — the mention fan-out is synchronous on publish but the
            // read is a separate session, so allow the row to settle.
            await expect(async () => {
                const after = await restGet<NotifResponse>(recipient!.request, recipient!.nonce, '/me/notifications?per_page=50');
                expect(after.status).toBe(200);
                const fresh = (after.body.items ?? []).filter(
                    (n) => n.type === 'bn.mention' && !beforeMentionIds.has(n.id)
                );
                // A new mention notification exists, authored by the mentioner, and
                // (when populated) pointing at the post we just created.
                const mine = fresh.find((n) => Number(n.sender_id) === 1 || Number(n.object_id) === createdId);
                expect(mine, `expected a new bn.mention for @${handle} (recipient #${recipientId})`).toBeTruthy();
            }).toPass({ timeout: 15_000 });
        } finally {
            await deletePostRest(page.request, authorNonce, createdId).catch(() => {});
            if (recipient) {
                await recipient.ctx.close().catch(() => {});
            }
        }
    });

    /**
     * J-983 a slow suggestion lookup never rewrites what the member already typed (card 10408199294).
     *
     * The @ / # typeahead fetches suggestions 200 ms after the last key. When the member
     * ends the word (space) before that lookup answers, the box must stay closed: the old
     * answer opened a dropdown for a word that no longer exists, and picking from it wrote
     * "@alenull<handle>" into the post. Every typeahead box shares one helper, so the
     * journey covers the composer (@ and #) and a comment box (@).
     *
     * Effect read-back: the comment is submitted and read from the post's comments route,
     * so the stored text, not just the field, is proven unchanged.
     */
    test('J-983 ending a word while suggestions load leaves the text exactly as typed', async ({ authenticatedPage: page }) => {
        let delay = 0;
        await page.route(/\/(members\?search=|hashtags\/autocomplete)/, async (route) => {
            if (delay) await new Promise((r) => setTimeout(r, delay));
            await route.continue();
        });
        const dropdownItems = page.locator('.bn-composer__typeahead-item');

        /** Type `text`, end the word while the lookup is in flight, then let it land. */
        async function race(box: import('@playwright/test').Locator, text: string): Promise<void> {
            delay = 1_200;
            await box.fill('');
            await box.pressSequentially(text, { delay: 30 });
            await page.waitForTimeout(400); // debounce passed, lookup in flight
            await box.press('Space');
            await page.waitForTimeout(1_600); // the late answer lands
            await expect(dropdownItems, `no suggestions open after "${text} "`).toHaveCount(0);
            // A member who clicks where the box would have been must not change the text.
            if (await dropdownItems.count()) await dropdownItems.first().click();
            await expect(box).toHaveValue(`${text} `);
            delay = 0;
        }

        // Type the start of a member who exists under that name. A fixed "@ali" matched
        // nobody once other journeys renamed the seeded member, and then the race checks
        // below passed on an empty answer instead of a late one.
        const otherName = (await wp(['user', 'get', process.env.BN_TEST_OTHER_USER ?? 'alice', '--field=display_name'])).trim();
        const q = otherName.replace(/[^A-Za-z]/g, '').slice(0, 3).toLowerCase();
        expect(q.length, `the second member (${otherName}) has a name to mention`).toBe(3);

        await page.goto(urls.feed);
        const nonce = await readRestNonce(page);
        const composer = page.locator(sel.composerTextarea).first();
        await composer.click();

        // Positive control: with no delay the typeahead works and inserts the pick.
        await composer.pressSequentially(`hi @${q}`, { delay: 60 });
        await expect(dropdownItems.first()).toBeVisible({ timeout: 5_000 });
        await dropdownItems.first().click();
        await expect(composer).not.toHaveValue(/null/);
        await expect(composer).toHaveValue(/^hi @\S+ ?$/);

        await race(composer, `hi @${q}`);
        await race(composer, 'see #e');
        await composer.fill('');

        // Comment box on a post of our own.
        const stamp = Date.now().toString().slice(-6);
        const created = await restPost<{ id?: number }>(page.request, nonce, '/posts', { content: `Quick update from the garden club meeting ${stamp}`, privacy: 'public' });
        const postId = created.body.id ?? 0;
        expect(postId, 'host post created').toBeGreaterThan(0);
        try {
            await page.goto(urls.feed);
            const host = page.locator(sel.postCard).filter({ hasText: `Quick update from the garden club meeting ${stamp}` }).first();
            await expect(host).toBeVisible({ timeout: 10_000 });
            await host.locator(sel.postComment).first().click();
            const input = host.locator(sel.commentInput).first();
            await expect(input).toBeVisible();
            await race(input, `Thanks for the tip ${stamp} @${q}`);
            // Enter adds a line in a comment box; the send button submits.
            await host.locator('[data-wp-on--click="actions.submitComment"]').first().click();
            // EFFECT: the stored comment is the text as typed.
            await expect.poll(async () => {
                const r = await restGet<{ items?: Array<{ content?: string }> }>(page.request, nonce, `/comments?object_type=post&object_id=${postId}`);
                return ((r.body.items ?? []).map((c) => c.content ?? '').find((c) => c.includes(stamp)) ?? '').trim();
            }, { timeout: 8_000 }).toBe(`Thanks for the tip ${stamp} @${q}`);
        } finally {
            await deletePostRest(page.request, nonce, postId).catch(() => {});
        }
    });

    /**
     * J-995 the @ / # typeahead works in the post edit form and the reply box (card 10470038669).
     *
     * Both boxes are built by post-card.js only when the member clicks Edit or Reply,
     * and the typeahead was attached to the composer and comment boxes alone, so
     * neither ever showed a suggestion and a mistyped handle saved as plain text.
     *
     * Effect: the suggestion list opens, Enter (edit) and Tab (reply) write the picked
     * handle into the box, and a # word asks the hashtag lookup. Fails on the pre-fix
     * store.js: no list, no lookup request.
     */
    test('J-995 editing a post and replying to a comment both suggest @members and #hashtags', async ({ authenticatedPage: page }) => {
        const dropdownItems = page.locator('.bn-composer__typeahead-item');
        const otherName = (await wp(['user', 'get', process.env.BN_TEST_OTHER_USER ?? 'alice', '--field=display_name'])).trim();
        const q = otherName.replace(/[^A-Za-z]/g, '').slice(0, 3).toLowerCase();
        expect(q.length, `the second member (${otherName}) has a name to mention`).toBe(3);

        await page.goto(urls.feed);
        const nonce = await readRestNonce(page);
        const stamp = Date.now().toString().slice(-6);
        const text = `Typeahead edit check ${stamp}`;
        const created = await restPost<{ id?: number }>(page.request, nonce, '/posts', { content: text, privacy: 'public' });
        const postId = created.body.id ?? 0;
        expect(postId, 'host post created').toBeGreaterThan(0);

        try {
            const comment = await restPost<{ id?: number }>(page.request, nonce, '/comments', { object_type: 'post', object_id: postId, content: `Reply target ${stamp}` });
            expect(comment.body.id ?? 0, 'comment to reply to created').toBeGreaterThan(0);

            await page.goto(urls.feed);
            const card = page.locator(sel.postCard).filter({ hasText: text }).first();
            await expect(card).toBeVisible({ timeout: 10_000 });

            // Edit form.
            const kebab = card.locator('.bn-post-card__menu');
            await kebab.click();
            await expect(kebab).toHaveAttribute('aria-expanded', 'true', { timeout: 5_000 });
            await card.locator('.bn-post-card__options-menu .bn-post-card__menu-item').filter({ hasText: /Edit/ }).first().click();
            const edit = card.locator('.bn-post-card__edit-input');
            await expect(edit).toBeVisible();
            await edit.click();
            await edit.press('End');
            await edit.pressSequentially(` @${q}`, { delay: 60 });
            await expect(dropdownItems.first(), 'edit box shows member suggestions').toBeVisible({ timeout: 5_000 });
            await edit.press('Enter');
            await expect(edit).toHaveValue(new RegExp(`^${text} @\\S+ $`));
            await expect(dropdownItems).toHaveCount(0);

            const hashLookup = page.waitForRequest(/hashtags\/autocomplete\?q=de/, { timeout: 5_000 });
            await edit.pressSequentially('#de', { delay: 60 });
            await hashLookup;
            await edit.press('Escape');
            await expect(dropdownItems).toHaveCount(0);
            await expect(edit, 'Escape closes the list, not the edit').toBeVisible();

            // Reply box, fresh page so the edit is abandoned unsaved.
            await page.goto(urls.feed);
            const host = page.locator(sel.postCard).filter({ hasText: text }).first();
            await host.locator(sel.postComment).first().click();
            const target = host.locator('.bn-comment-card').filter({ hasText: `Reply target ${stamp}` }).first();
            await expect(target).toBeVisible({ timeout: 8_000 });
            await target.locator('button').filter({ hasText: /Reply/ }).first().click();
            const reply = target.locator('.bn-comment__reply-input');
            await expect(reply).toBeVisible();
            await reply.pressSequentially(`@${q}`, { delay: 60 });
            await expect(dropdownItems.first(), 'reply box shows member suggestions').toBeVisible({ timeout: 5_000 });
            await reply.press('Tab');
            await expect(reply).toHaveValue(/^@\S+ $/);
        } finally {
            await deletePostRest(page.request, nonce, postId).catch(() => {});
        }
    });
});
