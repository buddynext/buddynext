import { test, expect } from '../_fixtures/auth.fixture';
import { sel, urls } from '../_fixtures/selectors';
import { readRestNonce, postIdOfCard, deletePostRest, restGet } from '../_fixtures/feed-wave1.helpers';

type ReactionCount = { count: number; has_reacted?: boolean; emoji?: string };
type PostRow = { reaction_count?: number; viewer_state?: { my_reaction?: string | null } };

/**
 * J-16 react to a post (B2), J-889-reaction-picker-comfort (below).
 *
 * WEAK ASSERTION REPLACED (Wave-3, 2026-08-10). The prior version asserted only
 * that the React button gained an `is-reacted`/`is-active` class, flipped
 * `aria-pressed`, or that the reaction-summary strip became visible — a pure
 * optimistic-UI signal. Every one of those flips client-side the instant the
 * emoji is clicked, so the test stayed GREEN even if `POST /reactions/toggle`
 * silently 500'd and the reaction row was never written. It was the single
 * largest false-confidence row in the matrix's WEAK cluster.
 *
 * Now effect-based: the reaction is made on a FRESH OWN post (count fully
 * controlled, deleted in finally) and every assertion reads server truth from
 * `GET /reactions?object_type=post&object_id={id}` — the same endpoint that
 * hydrates the summary. After reacting we assert `has_reacted=true` +
 * `count>=1`; after toggling the SAME emoji off we assert the server reverts to
 * `has_reacted=false` + `count=0`. A dead write path (optimistic flip over a
 * 500) leaves the row absent and fails the poll. The truth read survives a
 * reload, proving persistence rather than a class swap.
 *
 * Covers: cap-let-members-react-comment-and-reply
 * Roles: admin
 */
test.describe('feed / reactions', () => {
    const reactionPath = (id: number) => `/reactions?object_type=post&object_id=${id}`;

    const readReaction = async (page: import('@playwright/test').Page, nonce: string, id: number): Promise<ReactionCount> =>
        (await restGet<ReactionCount>(page.request, nonce, reactionPath(id))).body;

    test('J-16 reacting writes a reaction row; removing it reverts (server truth)', async ({ authenticatedPage: page }) => {
        let createdId = 0;
        let nonce = '';
        const stamp = Date.now().toString().slice(-6);
        const body = `Just got back from an amazing weekend camping trip ${stamp}`;

        try {
            // Fresh own post starts at zero reactions, so 0->1->0 is exercised end-to-end.
            await page.goto(urls.feed);
            await expect(page.locator(sel.composer).first()).toBeVisible();
            nonce = await readRestNonce(page);
            await page.locator(sel.composerTextarea).first().fill(body);
            await page.locator(sel.composerSubmit).first().click();
            await expect(page.locator(sel.postCard).filter({ hasText: body }).first()).toBeVisible({ timeout: 10_000 });

            // Reload so the card's reaction store is hydrated from the server.
            await page.goto(urls.feed);
            const card = page.locator(sel.postCard).filter({ hasText: body }).first();
            await expect(card).toBeVisible({ timeout: 10_000 });
            createdId = await postIdOfCard(page, body);
            expect(createdId).toBeGreaterThan(0);

            // Precondition truth: no reaction on a brand-new post.
            expect((await readReaction(page, nonce, createdId)).count).toBe(0);

            // React: open the picker, pick the first emoji.
            const reactBtn = card.locator(sel.postReact).first();
            await reactBtn.click();
            const emoji = card.locator(sel.postReactEmoji).first();
            await expect(emoji).toBeVisible({ timeout: 5_000 });
            await emoji.click();

            // Effect: the reaction row is written (server truth, not the button class).
            await expect
                .poll(async () => (await readReaction(page, nonce, createdId)).has_reacted, { timeout: 8_000 })
                .toBe(true);
            expect((await readReaction(page, nonce, createdId)).count).toBeGreaterThanOrEqual(1);
            // EFFECT: one reaction, not "some": the count moved by exactly one, the post row's
            // own counter moved with it, and the post route names my reaction.
            const reacted = await readReaction(page, nonce, createdId);
            expect(reacted.count, 'reactions on a fresh post after one reaction').toBe(1);
            expect(reacted.emoji, 'the emoji stored for me').toBeTruthy();
            const rowAfter = (await restGet<PostRow>(page.request, nonce, `/posts/${createdId}`)).body;
            expect(Number(rowAfter.reaction_count), 'reaction_count on the post row').toBe(1);
            expect(rowAfter.viewer_state?.my_reaction, 'viewer_state.my_reaction').toBe(reacted.emoji);

            // Persistence: the row survives a full reload (proves it is not an
            // optimistic in-memory flip that a reload would erase).
            await page.goto(urls.feed);
            await expect(page.locator(sel.postCard).filter({ hasText: body }).first()).toBeVisible({ timeout: 10_000 });
            expect((await readReaction(page, nonce, createdId)).has_reacted).toBe(true);

            // Remove: reopen the picker, pick the SAME emoji -> toggles the reaction off.
            const card2 = page.locator(sel.postCard).filter({ hasText: body }).first();
            await card2.locator(sel.postReact).first().click();
            const emoji2 = card2.locator(sel.postReactEmoji).first();
            await expect(emoji2).toBeVisible({ timeout: 5_000 });
            await emoji2.click();

            // Effect: the server reverts to no reaction.
            await expect
                .poll(async () => (await readReaction(page, nonce, createdId)).has_reacted, { timeout: 8_000 })
                .toBe(false);
            expect((await readReaction(page, nonce, createdId)).count).toBe(0);
            const rowCleared = (await restGet<PostRow>(page.request, nonce, `/posts/${createdId}`)).body;
            expect(Number(rowCleared.reaction_count), 'reaction_count after removing').toBe(0);
            expect(rowCleared.viewer_state?.my_reaction ?? null, 'viewer_state.my_reaction after removing').toBeNull();
        } finally {
            await deletePostRest(page.request, nonce, createdId).catch(() => {});
        }
    });

    /**
     * J-879-reaction-count-follows-reactions: a post nobody reacted to offers no
     * "See all 0 reactions"; the first reaction brings the count in, and removing the
     * last one takes it away again, both without a reload.
     */
    test('J-879 no reaction count at zero; it appears with the first reaction and goes with the last, without reload', async ({ authenticatedPage: page }) => {
        let createdId = 0;
        let nonce = '';
        const stamp = Date.now().toString().slice(-6);
        const body = `The community garden plots open for sign-ups on Monday ${stamp}`;
        try {
            await page.goto(urls.feed);
            nonce = await readRestNonce(page);
            const created = await page.request.post('/wp-json/buddynext/v1/posts', { headers: { 'X-WP-Nonce': nonce }, data: { type: 'text', content: body } });
            expect(created.status(), 'seed post').toBe(201);
            createdId = Number(((await created.json()) as { id?: number }).id);

            await page.goto(urls.feed);
            const card = page.locator(sel.postCard).filter({ hasText: body }).first();
            await expect(card).toBeVisible({ timeout: 10_000 });
            const summary = card.locator('.bn-post-card__reaction-summary');
            const trigger = card.locator('.bn-post-card__reactors-trigger');
            // Marks this document, so a reload anywhere below is caught.
            await page.evaluate(() => ((window as unknown as { __bnNoReload: boolean }).__bnNoReload = true));

            // Zero: no count, no "See all 0 reactions" for anyone, sighted or not.
            await expect(summary).toBeHidden();
            await expect(trigger).not.toHaveAttribute('aria-label', /.+/);
            await expect(card.getByRole('button', { name: /0 reactions?/ })).toHaveCount(0);
            await expect(card).not.toContainText(/See (all )?0 reactions?/);

            // First reaction: the count arrives in place.
            await card.locator(sel.postReact).first().click();
            await expect(card.locator(sel.postReactEmoji).first()).toBeVisible();
            await card.locator(sel.postReactEmoji).first().click();
            await expect(summary).toBeVisible();
            await expect(trigger).toHaveAttribute('aria-label', 'See 1 reaction');
            await expect.poll(async () => (await readReaction(page, nonce, createdId)).count).toBe(1);

            // Last reaction removed: the count goes again.
            await card.locator(sel.postReact).first().click();
            await expect(card.locator(sel.postReactEmoji).first()).toBeVisible();
            await card.locator(sel.postReactEmoji).first().click();
            await expect(summary).toBeHidden();
            await expect(trigger).not.toHaveAttribute('aria-label', /.+/);
            await expect.poll(async () => (await readReaction(page, nonce, createdId)).count).toBe(0);
            expect(await page.evaluate(() => (window as unknown as { __bnNoReload?: boolean }).__bnNoReload), 'no reload happened').toBe(true);

            // And a fresh render at zero agrees.
            await page.goto(urls.feed);
            await expect(page.locator(sel.postCard).filter({ hasText: body }).first().locator('.bn-post-card__reaction-summary')).toBeHidden({ timeout: 10_000 });
        } finally {
            await deletePostRest(page.request, nonce, createdId).catch(() => {});
        }
    });

    test('J-879 a new post in the feed leaves my reaction and my comment on the post below as they were', async ({ authenticatedPage: page }) => {
        const stamp = Date.now().toString().slice(-6);
        const older = `The ridge trail is clear again after the storm ${stamp}`;
        const newer = `Bringing soup for everyone on Thursday ${stamp}`;
        const reply = `Great news, see you there ${stamp}`;
        const ids: number[] = [];
        let nonce = '';
        try {
            await page.goto(urls.feed);
            nonce = await readRestNonce(page);
            const created = await page.request.post('/wp-json/buddynext/v1/posts', { headers: { 'X-WP-Nonce': nonce }, data: { type: 'text', content: older } });
            expect(created.status(), 'seed post').toBe(201);
            ids.push(Number(((await created.json()) as { id?: number }).id));

            await page.goto(urls.feed);
            const card = page.locator(sel.postCard).filter({ hasText: older }).first();
            await card.locator(sel.postReact).first().click();
            await card.locator(sel.postReactEmoji).first().click();
            await expect.poll(async () => (await readReaction(page, nonce, ids[0])).count).toBe(1);
            await card.locator(sel.postComment).first().click();
            await card.locator(sel.commentInput).first().fill(reply);
            await card.locator('[data-wp-on--click="actions.submitComment"]').first().click();
            await expect(card.locator('.bn-comment-card').filter({ hasText: reply })).toBeVisible();

            // Posting swaps the feed in place; the older card keeps one chip and its open thread.
            await page.locator(sel.composerTextarea).first().fill(newer);
            await page.locator(sel.composerSubmit).first().click();
            await expect(page.locator(sel.postCard).filter({ hasText: newer }).first()).toBeVisible({ timeout: 10_000 });
            ids.push(await postIdOfCard(page, newer));
            await expect(card.locator('.bn-post-card__summary-chip--reaction')).toHaveCount(1);
            await expect(card.locator('.bn-comment-card').filter({ hasText: reply })).toBeVisible();
        } finally {
            for (const id of ids) await deletePostRest(page.request, nonce, id).catch(() => {});
        }
    });

    /**
     * J-889-reaction-picker-comfort: the button says Like until I react, the picker opens from its
     * button in either reading direction with 40px targets, nothing animated is downloaded until
     * it is asked for, and reduced motion means no motion.
     */
    test.describe('J-889 picker', () => {
        type Seeded = { page: import('@playwright/test').Page; card: import('@playwright/test').Locator; animated: string[] };
        const withPost = async (page: import('@playwright/test').Page, run: (s: Seeded) => Promise<void>, before?: () => Promise<void>): Promise<void> => {
            const animated: string[] = [];
            page.on('request', (r) => {
                if (/emoji-animated/.test(r.url())) animated.push(r.url());
            });
            await page.goto(urls.feed);
            const nonce = await readRestNonce(page);
            const res = await page.request.post('/wp-json/buddynext/v1/posts', {
                headers: { 'X-WP-Nonce': nonce },
                data: { type: 'text', content: `Morning swim was colder than it looked ${Date.now().toString().slice(-6)}` },
            });
            const id = Number(((await res.json()) as { id?: number }).id);
            try {
                expect(id).toBeGreaterThan(0);
                await before?.();
                await page.goto(`/p/${id}/`, { waitUntil: 'load' });
                const card = page.locator('.bn-single-post .bn-post-card').first();
                await expect(card).toBeVisible();
                await run({ page, card, animated });
            } finally {
                await deletePostRest(page.request, nonce, id);
            }
        };
        const picker = '.bn-post-card__emoji-picker';
        const option = '.bn-post-card__emoji-btn';

        test('reads Like, opens from its button both ways round, 40px targets', async ({ authenticatedPage: page }) => {
            await withPost(page, async ({ card }) => {
                const button = card.locator(sel.postReact).first();
                await expect(button.locator('.bn-post-card__action-label')).toHaveText('Like');
                for (const dir of ['ltr', 'rtl'] as const) {
                    await page.evaluate((d) => document.documentElement.setAttribute('dir', d), dir);
                    await button.scrollIntoViewIfNeeded();
                    await button.click();
                    await expect(card.locator(picker)).toBeVisible();
                    const b = (await button.boundingBox())!;
                    const p = (await card.locator(picker).boundingBox())!;
                    const start = dir === 'ltr' ? Math.abs(p.x - b.x) : Math.abs(p.x + p.width - (b.x + b.width));
                    expect(start, `${dir}: picker starts where its button starts`).toBeLessThanOrEqual(12);
                    expect(Math.min(Math.abs(p.y + p.height - b.y), Math.abs(p.y - (b.y + b.height))), `${dir}: and touches it`).toBeLessThanOrEqual(16);
                    const sizes = await card.locator(option).evaluateAll((els) => els.map((e) => [(e as HTMLElement).offsetWidth, (e as HTMLElement).offsetHeight]));
                    expect(sizes.length).toBeGreaterThanOrEqual(6);
                    for (const [w, h] of sizes) {
                        expect(w, 'reaction width').toBeGreaterThanOrEqual(40);
                        expect(h, 'reaction height').toBeGreaterThanOrEqual(40);
                    }
                    await page.keyboard.press('Escape');
                    await expect(card.locator(picker)).toBeHidden();
                }
                await page.evaluate(() => document.documentElement.setAttribute('dir', 'ltr'));
                // Reacting names the reaction; taking it back says Like again.
                await button.click();
                await card.locator(option).nth(1).click();
                await expect(button.locator('.bn-post-card__action-label')).toHaveText('Love');
                await button.click();
                await card.locator(option).nth(1).click();
                await expect(button.locator('.bn-post-card__action-label')).toHaveText('Like');
            });
        });

        test('downloads nothing animated until the picker opens', async ({ authenticatedPage: page }) => {
            await withPost(page, async ({ card, animated }) => {
                await page.waitForLoadState('networkidle').catch(() => undefined);
                expect(animated, 'animated files requested by loading the page').toEqual([]);
                if (!(await card.locator(`${picker} img[data-animated-src]`).count())) return; // Free alone ships stills only.
                await card.locator(sel.postReact).first().click();
                await expect.poll(() => animated.length, { message: 'opening the picker fetches them' }).toBeGreaterThan(0);
                await expect(card.locator(`${picker} img[data-animated="1"]`).first()).toBeVisible();
            });
        });

        test('reduced motion: no animated file, no lift, no burst', async ({ authenticatedPage: page }) => {
            const motion = async (reduce: boolean) => {
                let seen = { fetched: 0, lift: '', burst: false };
                await withPost(
                    page,
                    async ({ card, animated }) => {
                        // The burst lasts 600 ms: note any that starts rather than racing it.
                        await page.evaluate(() => {
                            const w = window as unknown as { bnBursts: number };
                            w.bnBursts = 0;
                            document.addEventListener('animationstart', (e) => { if (e.animationName === 'bn-react-burst') w.bnBursts++; }, true);
                        });
                        const button = card.locator(sel.postReact).first();
                        await button.click();
                        const love = card.locator(option).nth(1);
                        await expect(love).toBeVisible();
                        await page.keyboard.press('Tab');
                        await love.focus();
                        await page.waitForTimeout(350);
                        const lift = await love.evaluate((e) => getComputedStyle(e).transform);
                        const fetched = animated.length;
                        await love.click();
                        await expect(button.locator('.bn-post-card__action-label')).toHaveText('Love');
                        await page.waitForTimeout(700);
                        seen = { fetched, lift, burst: (await page.evaluate(() => (window as unknown as { bnBursts: number }).bnBursts)) > 0 };
                    },
                    () => page.emulateMedia({ reducedMotion: reduce ? 'reduce' : 'no-preference' })
                );
                return seen;
            };
            const still = await motion(true);
            expect(still).toEqual({ fetched: 0, lift: 'none', burst: false });
            // The same steps without the setting do move, so the line above means something.
            const moving = await motion(false);
            expect(moving.burst, 'a burst plays by default').toBe(true);
            expect(moving.lift, 'the focused reaction lifts by default').not.toBe('none');
        });

        test('a mark plays on hover with a mouse only', async ({ authenticatedPage: page }) => {
            await withPost(page, async ({ card }) => {
                test.skip(!(await card.locator(`${picker} img[data-animated-src]`).count()), 'No animated set without BuddyNext Pro.');
                const button = card.locator(sel.postReact).first();
                await button.click();
                await card.locator(option).nth(1).click();
                await expect(button.locator('.bn-post-card__action-label')).toHaveText('Love');
                await expect(card.locator(picker)).toBeHidden();
                const point = (type: string) => button.evaluate((el, t) => el.dispatchEvent(new PointerEvent('pointerover', { bubbles: true, pointerType: t })), type);
                await page.mouse.move(0, 0);
                await point('touch');
                await page.waitForTimeout(600);
                await expect(card.locator('.bn-emoji-live'), 'a finger never starts it').toHaveCount(0);
                if (await page.evaluate(() => !window.matchMedia('(hover: hover)').matches)) {
                    await point('mouse');
                    await page.waitForTimeout(600);
                    await expect(card.locator('.bn-emoji-live'), 'nor does a device that cannot hover').toHaveCount(0);
                    return;
                }
                await button.hover();
                await expect(card.locator('.bn-emoji-live').first()).toBeVisible();
                await page.mouse.move(0, 0);
                await expect(card.locator('.bn-emoji-live')).toHaveCount(0);
            });
        });
    });
});
