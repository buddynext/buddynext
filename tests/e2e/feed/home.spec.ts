import { test, expect } from '../_fixtures/auth.fixture';
import { softSkip } from '../_fixtures/precondition';
import { sel, urls } from '../_fixtures/selectors';
import { postIdOfCard } from '../_fixtures/feed-wave1.helpers';
import { restList, idsOf } from '../_fixtures/effects';
import type { Page } from '@playwright/test';

/** Post ids the home feed route serves this member, walking the cursor until `want` are in hand. */
async function homeFeedIds(page: Page, want: number): Promise<number[]> {
    const ids: number[] = [];
    let cursor = '';
    for (let i = 0; i < 6 && ids.length < want; i++) {
        const r = await restList(page, `/feed/home?per_page=50${cursor ? `&cursor=${encodeURIComponent(cursor)}` : ''}`);
        if (r.status !== 200) {
            break;
        }
        ids.push(...idsOf(r.data));
        cursor = String((r.data as { next_cursor?: string | null } | null)?.next_cursor ?? '');
        if (!cursor) {
            break;
        }
    }
    return ids;
}

/**
 * J-11-feed-home-loads, plus the pagination assertions that were missing.
 *
 * Covers: cap-run-an-activity-feed-members-post-to
 * Roles: admin
 */
test.describe('feed / home', () => {
    /**
     * WEAK ASSERTION REPLACED (Wave-4, 2026-08-10). The prior "renders shell +
     * composer" asserted only presence (`composer count > 0`) — a composer that
     * renders but cannot be typed into, and a feed with no real content, both
     * passed. It is now effect-based: the composer textarea actually accepts and
     * echoes input (proving it is a live, editable field, not an inert shell),
     * and the feed carries at least one real post card whose server post id
     * resolves (proving the shell rendered real feed content, not an empty frame).
     */
    test('J-11 home shell renders a usable composer over real feed content', async ({ authenticatedPage: page }, testInfo) => {
        await page.goto(urls.feed);
        await expect(page.locator(sel.app)).toBeVisible();
        await expect(page.locator(sel.appMain)).toBeVisible();

        // The composer is not just present — it is editable.
        const ta = page.locator(sel.composerTextarea).first();
        await expect(ta).toBeVisible();
        const probe = `Morning from the farmers market ${Date.now().toString().slice(-6)}`;
        await ta.fill(probe);
        await expect(ta).toHaveValue(probe);
        await ta.fill(''); // leave the composer as found (do not publish).

        // The shell rendered real feed content: a card whose server id resolves.
        const firstCard = page.locator(sel.postCard).first();
        if (!(await firstCard.isVisible().catch(() => false))) {
            softSkip(testInfo, 'Home feed genuinely empty for this actor — no post card to resolve.');
            return;
        }
        const text = (await firstCard.innerText().catch(() => '')).trim();
        const id = await postIdOfCard(page, text.split('\n')[0] ?? '');
        expect(id, 'a rendered feed card must carry a resolvable server post id').toBeGreaterThan(0);
        // EFFECT: the card the shell rendered is a post the home feed route serves this member.
        const rest = await restList(page, '/feed/home?per_page=20');
        expect(rest.status, 'GET /feed/home').toBe(200);
        expect(idsOf(rest.data), `post ${id} rendered first on screen is not in the first REST page`).toContain(id);
    });

    /**
     * WEAK ASSERTION REPLACED (Wave-4, 2026-08-10). The prior test asserted
     * `postCount > 0 OR empty > 0` — it could never fail as long as the page
     * rendered anything, and never forced or identified a specific empty state.
     * It now forces a genuinely empty surface — the Network filter for an actor
     * with no accepted connections — and asserts the SPECIFIC empty-state card
     * for that filter: `.bn-feed-empty[data-filter="network"]` with its exact
     * "Build your network" heading and a real CTA. If the actor unexpectedly has
     * network posts (the empty precondition is genuinely absent) the spec
     * soft-skips with a reason rather than pass on a non-empty page.
     */
    test('J-11 an empty feed filter renders its specific empty-state card', async ({ authenticatedPage: page }, testInfo) => {
        await page.goto(`${urls.feed}?filter=network`, { waitUntil: 'domcontentloaded' });
        await expect(page.locator(sel.app)).toBeVisible();

        // EFFECT: the screen and the route agree on whether the Network feed has posts, so the
        // empty-state card below is shown for a feed that really is empty.
        const rest = await restList(page, '/feed/home?filter=network&per_page=20');
        expect(rest.status, 'GET /feed/home?filter=network').toBe(200);
        const onScreen = await page.locator(sel.postCard).count();
        expect(onScreen > 0, `screen cards ${onScreen}, REST items ${rest.items.length}`).toBe(rest.items.length > 0);

        if ((await page.locator(sel.postCard).count()) > 0) {
            softSkip(testInfo, 'Actor has network posts — the empty precondition for the Network filter is not met.');
            return;
        }

        const emptyCard = page.locator('.bn-feed-empty[data-filter="network"]').first();
        await expect(emptyCard, 'the Network filter must render its own empty-state card').toBeVisible();
        await expect(emptyCard.locator('.bn-feed-empty__title')).toHaveText(/Build your network/i);
        await expect(emptyCard.locator('.bn-feed-empty__cta')).toBeVisible();
    });

    /**
     * Load more appends the next page and advances the cursor.
     *
     * Uncovered until now, which is how the cost in GitHub #141 went unmeasured:
     * the control worked, so nothing failed, and nobody looked at what it cost
     * or whether it kept its promise past the first click.
     *
     * Asserts the member-visible contract only — more cards afterwards, none of
     * them duplicated, and the control either advances or retires. Deliberately
     * says nothing about HOW the page is fetched, so the pending move off the
     * whole-document region swap does not have to rewrite this test.
     */
    test('Load more appends a page without duplicating what is already shown', async ({ authenticatedPage: page }, testInfo) => {
        await page.goto(urls.feed);
        await expect(page.locator(sel.app)).toBeVisible();

        const control = page.locator(sel.feedLoadMore).first();
        if (!(await control.isVisible().catch(() => false))) {
            softSkip(testInfo, 'Feed has one page or fewer — no Load more control to exercise.');
            return;
        }

        const idsOf = async () =>
            (await page.locator(`${sel.postCard}[data-post-id]`).evaluateAll(
                (els) => els.map((e) => (e as HTMLElement).dataset.postId || '')
            )).filter(Boolean);

        const before = await idsOf();
        expect(before.length, 'feed rendered no identifiable post cards').toBeGreaterThan(0);

        await control.click();

        // The control is replaced by the swap, so poll on the card count rather
        // than waiting on an element that is about to be recreated.
        await expect
            .poll(async () => (await idsOf()).length, { timeout: 15_000 })
            .toBeGreaterThan(before.length);

        const after = await idsOf();

        // No duplicates. Cumulative ?shown=N pagination re-renders everything
        // already on screen, so an off-by-one in the window shows up here first.
        expect(after.length - new Set(after).size, `duplicate post ids after Load more: ${after.length - new Set(after).size}`).toBe(0);

        // Everything that was on screen is still on screen: appending must not
        // drop what the member was reading.
        const missing = before.filter((id) => !after.includes(id));
        expect(missing, `posts disappeared after Load more: ${missing.join(', ')}`).toHaveLength(0);

        // EFFECT: the appended cards are posts the home feed route serves this member, not
        // strays from another scope. Ten ids of slack absorb posts published mid-run.
        const servedIds = await homeFeedIds(page, after.length + 10);
        const stray = after.filter((id) => !servedIds.includes(Number(id)));
        expect(stray, `cards after Load more that the home feed route does not serve: ${stray.join(', ')}`).toHaveLength(0);

        // The control either offers another page or retires. Still showing a
        // control that yields nothing is the failure this guards.
        const stillThere = await page.locator(sel.feedLoadMore).first().isVisible().catch(() => false);
        if (stillThere) {
            const href = await page.locator(sel.feedLoadMore).first().getAttribute('href');
            expect(href, 'Load more is still visible but has no href to advance to').toBeTruthy();
        }
    });
    /**
     * Load more swaps from a prefetched page (card 10171389945).
     *
     * The next page is fetched by the router while the control is still two
     * screens away, so the click swaps from cache: one request for the URL, made
     * before the click. The swap keeps the reader's scroll position, and the cards
     * it brings in are live islands (menu opens, reaction picker opens).
     */
    test('J-11 Load more swaps from a prefetch, keeps scroll, and the new cards work', async ({ authenticatedPage: page }, testInfo) => {
        await page.emulateMedia({ reducedMotion: 'reduce' }); // Auto-advance off: the click is ours.
        await page.goto(urls.feed);
        const control = page.locator('#bn-load-more .bn-load-more__btn');
        if (!(await control.count())) {
            softSkip(testInfo, 'Feed has one page or fewer — no Load more control to exercise.');
            return;
        }
        const href = ((await control.getAttribute('href')) || '').split('#')[0];
        const next = new URL(href, page.url()).href;
        const fetched: number[] = [];
        let clickedAt = 0;
        page.on('request', (r) => { if (r.url() === next) { fetched.push(Date.now()); } });

        const y0 = await control.evaluate((el) => el.getBoundingClientRect().top + window.scrollY);
        await page.evaluate((y) => window.scrollTo(0, Math.max(0, y - 1500)), y0);
        await expect.poll(() => fetched.length, { timeout: 15_000, message: 'next page was not prefetched' }).toBe(1);
        await page.waitForTimeout(500);

        await page.evaluate((y) => window.scrollTo(0, Math.max(0, y - 500)), y0);
        const scrollBefore = await page.evaluate(() => window.scrollY);
        const cards = page.locator('[data-wp-router-region="buddynext/feed"] .bn-post-card');
        const n0 = await cards.count();
        clickedAt = Date.now();
        await control.click();
        await expect.poll(() => cards.count(), { timeout: 15_000 }).toBeGreaterThan(n0);

        expect(fetched.length, 'the click fetched the page again instead of using the prefetch').toBe(1);
        expect(fetched[0], 'the prefetch did not happen before the click').toBeLessThan(clickedAt);
        expect(Math.abs((await page.evaluate(() => window.scrollY)) - scrollBefore), 'Load more moved the reader').toBeLessThanOrEqual(2);

        const fresh = cards.nth(n0);
        const menu = fresh.locator('.bn-post-card__menu');
        await menu.click();
        await expect(menu, 'menu on a swapped-in card is dead').toHaveAttribute('aria-expanded', 'true');
        await menu.click();
        await fresh.locator('.bn-post-card__action-btn--react').click();
        await expect(fresh.locator(`${sel.postReactPicker} button`).first(), 'reaction picker on a swapped-in card is dead').toBeVisible();
    });

    /**
     * A prefetch older than a minute is not swapped in: the reader who lingered
     * gets current counts and order, so the click fetches the page again.
     */
    test('J-11 Load more refetches when the prefetch has aged', async ({ authenticatedPage: page }, testInfo) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await page.goto(urls.feed);
        const control = page.locator('#bn-load-more .bn-load-more__btn');
        if (!(await control.count())) {
            softSkip(testInfo, 'Feed has one page or fewer — no Load more control to exercise.');
            return;
        }
        const next = new URL(((await control.getAttribute('href')) || '').split('#')[0], page.url()).href;
        let fetched = 0;
        page.on('request', (r) => { if (r.url() === next) { fetched++; } });

        const y0 = await control.evaluate((el) => el.getBoundingClientRect().top + window.scrollY);
        await page.evaluate((y) => window.scrollTo(0, Math.max(0, y - 1500)), y0);
        await expect.poll(() => fetched, { timeout: 15_000, message: 'next page was not prefetched' }).toBe(1);

        // Age the prefetch past its 60s life without waiting a minute.
        await page.evaluate(() => { const now = Date.now; Date.now = () => now() + 61_000; });
        const cards = page.locator('[data-wp-router-region="buddynext/feed"] .bn-post-card');
        const n0 = await cards.count();
        await control.click();
        await expect.poll(() => cards.count(), { timeout: 15_000 }).toBeGreaterThan(n0);
        expect(fetched, 'an aged prefetch was swapped in instead of fetching the page again').toBe(2);
    });
});
