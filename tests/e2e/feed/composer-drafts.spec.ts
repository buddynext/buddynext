import { test, expect } from '../_fixtures/auth.fixture';
import { loginAs } from '../_fixtures/actor';
import { urls } from '../_fixtures/selectors';
import { bnApi } from '../_fixtures/spaces-rest';
import type { Page } from '@playwright/test';

/** Where the draft actually lives: the member's drafts route, or the browser store. */
async function draftStored(page: Page, content: string): Promise<boolean> {
    const rest = await bnApi(page, 'GET', '/me/drafts');
    if (rest.status === 200 && JSON.stringify(rest.data ?? '').includes(content)) {
        return true;
    }
    return page.evaluate((needle) => Object.keys(localStorage).some((k) => (localStorage.getItem(k) ?? '').includes(needle)), content);
}

/** Open the feed with a draft on the site only; its answer waits until arrive() is called. */
async function openWithDraftOnItsWay(page: Page): Promise<{ content: string; arrive: () => Promise<void> }> {
    await page.goto(urls.feed);
    // Long enough to grow the box well past its empty height.
    const content = [...Array(12).keys()].map((n) => `Line ${n + 1} about the weekend market`).join('\n') + ` ${Date.now().toString().slice(-6)}`;
    const saved = await bnApi(page, 'POST', '/me/drafts', { space_id: 0, payload: { content, privacy: 'public', savedAt: Date.now() } });
    expect(saved.status, 'the site holds the draft').toBeLessThan(300);
    // No copy in this browser, whatever the first load stored: the text can only come from the site.
    // Held inside the page: a request answered by the service worker never reaches page.route().
    await page.addInitScript(() => {
        localStorage.clear();
        const real = window.fetch.bind(window);
        const w = window as unknown as { bnArrive: () => void; bnArrived?: boolean };
        const held = new Promise<void>((done) => { w.bnArrive = done; });
        window.fetch = async (input: RequestInfo | URL, init?: RequestInit) => {
            const url = String(input instanceof Request ? input.url : input);
            const drafts = decodeURIComponent(url).includes('/me/drafts') && (init?.method ?? 'GET') === 'GET';
            if (drafts) { await held; }
            const res = await real(input, init);
            if (drafts) { w.bnArrived = true; }
            return res;
        };
    });
    await page.goto(urls.feed);
    return {
        content,
        arrive: async () => {
            await page.evaluate(() => (window as unknown as { bnArrive: () => void }).bnArrive());
            await page.waitForFunction(() => (window as unknown as { bnArrived?: boolean }).bnArrived);
            await page.waitForTimeout(700);
        },
    };
}

const MEMBER_LOGIN = process.env.BN_TEST_OTHER_USER ?? 'alice';

/**
 * J-76-composer-draft.
 *
 * Wave-2 B: composer drafts persist across page reloads via localStorage.
 *
 * Covers: cap-keep-a-draft-in-the-composer-so-it-isn-t-lost
 * Roles: admin, member
 */
test.describe('feed / composer drafts', () => {

    test('typing in the composer survives a page refresh', async ({ authenticatedPage: page }) => {
        await page.goto(urls.feed);

        const stamp   = Date.now().toString().slice(-6);
        const content = `Half-written thoughts about the weekend market ${stamp}`;

        const textarea = page.locator('.bn-composer__prompt').first();
        await expect(textarea).toBeVisible();
        await textarea.click();
        await textarea.fill(content);

        // Wait past the 1500ms debounce so localStorage settles.
        await page.waitForTimeout(1800);

        // 'Draft saved' status briefly visible.
        const status = page.locator('.bn-composer__draft-status').first();
        await expect(status).toBeVisible();
        // EFFECT: the draft is in the store the next load reads, not only in the status text.
        await expect.poll(() => draftStored(page, content), { timeout: 5_000 }).toBe(true);

        // Hard refresh; the prompt should re-hydrate from localStorage.
        await page.reload();

        const restored = page.locator('.bn-composer__prompt').first();
        await expect(restored).toBeVisible();
        await expect(restored).toHaveValue(content);
    });

    test('discard draft link clears the prompt + localStorage', async ({ authenticatedPage: page }) => {
        await page.goto(urls.feed);

        const stamp    = Date.now().toString().slice(-6);
        const content  = `Changed my mind about posting this ${stamp}`;

        const textarea = page.locator('.bn-composer__prompt').first();
        await textarea.click();
        await textarea.fill(content);
        await page.waitForTimeout(1800);

        const discard = page.locator('.bn-composer__draft-discard').first();
        await expect(discard).toBeVisible();
        await discard.click();

        await expect(textarea).toHaveValue('');
        // EFFECT: discard emptied the store, so nothing can come back on the next load.
        await expect.poll(() => draftStored(page, content), { timeout: 5_000 }).toBe(false);

        await page.reload();
        const reloaded = page.locator('.bn-composer__prompt').first();
        await expect(reloaded).toHaveValue('');
    });

    /**
     * The "Draft saved" text times out after 2s; the discard button must not go with it,
     * and it must look like the composer's other icon buttons (it shipped with the
     * browser's 2px outset black border).
     */
    test('the discard button stays after the saved status fades', async ({ authenticatedPage: page }) => {
        await page.goto(urls.feed);

        const content  = `Not sure about this one yet ${Date.now().toString().slice(-6)}`;
        const textarea = page.locator('.bn-composer__prompt').first();
        await textarea.click();
        await textarea.fill(content);
        await page.waitForTimeout(1800);

        const status  = page.locator('.bn-composer__draft-status').first();
        const discard = page.locator('.bn-composer__draft-discard').first();
        await expect(status).toBeVisible();
        await page.waitForTimeout(4_000);
        await expect(status).toBeHidden();
        await expect(discard).toBeVisible();
        await expect(discard).toHaveAttribute('aria-label', /.+/);
        expect(await discard.evaluate((el) => getComputedStyle(el).borderTopWidth)).toBe('0px');
        if (process.env.BN_SHOT_DIR) {
            const box = (await page.locator('.bn-composer').first().boundingBox())!;
            await page.screenshot({ path: `${process.env.BN_SHOT_DIR}/composer-discard-${page.viewportSize()?.width}.png`, clip: box });
        }

        // Clean up through the control itself.
        await discard.click();
        await expect(textarea).toHaveValue('');
        await expect(discard).toBeHidden();
        await expect.poll(() => draftStored(page, content), { timeout: 5_000 }).toBe(false);
    });

    /**
     * Member leg. The draft is a per-browser localStorage effect, but the
     * promise is written from the member's own composer, not the admin's — a
     * regression scoped to a non-admin capability path (e.g. a draft key keyed
     * off a capability check) would not show up walking only as admin.
     */
    test('member  -  a member draft survives a page refresh', async ({ page }) => {
        await loginAs(page, MEMBER_LOGIN);
        await page.goto(urls.feed);

        const stamp   = Date.now().toString().slice(-6);
        const content = `Still deciding what to share from the hike ${stamp}`;

        const textarea = page.locator('.bn-composer__prompt').first();
        await expect(textarea).toBeVisible();
        await textarea.click();
        await textarea.fill(content);

        // Wait past the 1500ms debounce so localStorage settles.
        await page.waitForTimeout(1800);

        const status = page.locator('.bn-composer__draft-status').first();
        await expect(status).toBeVisible();
        // EFFECT: the draft is in the store the next load reads, not only in the status text.
        await expect.poll(() => draftStored(page, content), { timeout: 5_000 }).toBe(true);

        // Hard refresh; the prompt should re-hydrate from localStorage.
        await page.reload();

        const restored = page.locator('.bn-composer__prompt').first();
        await expect(restored).toBeVisible();
        await expect(restored).toHaveValue(content);
    });

    /**
     * Cross-device leg. The draft lives in the member's /me/drafts slot, shared with
     * the app: a draft typed here reaches the slot, a browser with no local copy
     * restores it from the site, a draft the app wrote shows up here, and
     * publishing clears the slot so it cannot come back on another device.
     */
    test('member  -  the web composer and the app share one draft', async ({ page, browser }, testInfo) => {
        await loginAs(page, MEMBER_LOGIN);
        await page.goto(urls.feed);
        await bnApi(page, 'DELETE', '/me/drafts');

        const stamp   = Date.now().toString().slice(-6);
        const content = `Typed on the laptop ${stamp}`;
        const textarea = page.locator('.bn-composer__prompt').first();
        await textarea.click();
        await textarea.fill(content);

        // EFFECT: the draft reaches the site slot, not only this browser.
        await expect.poll(async () => {
            const r = await bnApi(page, 'GET', '/me/drafts');
            return (r.data as { payload?: { content?: string } })?.payload?.content ?? '';
        }, { timeout: 8_000 }).toBe(content);

        // A second device: no localStorage, same member. It restores from the site.
        const other = await browser.newContext({ viewport: page.viewportSize() ?? undefined });
        const second = await other.newPage();
        await loginAs(second, MEMBER_LOGIN);
        await second.goto(urls.feed);
        await expect(second.locator('.bn-composer__prompt').first()).toHaveValue(content, { timeout: 8_000 });
        await testInfo.attach('second-device-restored', { body: await second.screenshot(), contentType: 'image/png' });
        await other.close();

        // The app saves a newer draft into the slot; the web composer shows it on the next load.
        const appText = `Written in the app ${stamp}`;
        await bnApi(page, 'POST', '/me/drafts', { payload: { content: appText, privacy: 'public', spaceId: 0, savedAt: Date.now() + 1000 } });
        await page.reload();
        await expect(page.locator('.bn-composer__prompt').first()).toHaveValue(appText, { timeout: 8_000 });
        await testInfo.attach('app-draft-on-web', { body: await page.screenshot(), contentType: 'image/png' });

        // Publish clears the slot.
        await page.locator('button.bn-composer__submit').first().click();
        await expect.poll(async () => {
            const r = await bnApi(page, 'GET', '/me/drafts');
            return JSON.stringify((r.data as { payload?: unknown })?.payload ?? null);
        }, { timeout: 8_000 }).toBe('[]');
        await page.goto(urls.feed);
        await expect(page.locator('.bn-composer__prompt').first()).toHaveValue('');
    });

    /** Negative: a draft the app keeps for a Space never fills the home composer. */
    test('member  -  a Space draft from the app stays out of the home composer', async ({ page }) => {
        await loginAs(page, MEMBER_LOGIN);
        await page.goto(urls.feed);
        const text = `For the space only ${Date.now().toString().slice(-6)}`;
        await bnApi(page, 'POST', '/me/drafts', { payload: { content: text, privacy: 'public', spaceId: 999999, savedAt: Date.now() } });
        await page.reload();
        await page.waitForTimeout(1500);
        await expect(page.locator('.bn-composer__prompt').first()).not.toHaveValue(text);
        // The slot is untouched: loading home does not delete a draft that belongs elsewhere.
        const r = await bnApi(page, 'GET', '/me/drafts');
        expect((r.data as { payload?: { content?: string } })?.payload?.content).toBe(text);
        await bnApi(page, 'DELETE', '/me/drafts');
    });

    /**
     * The site copy of a draft arrives after the page opens. Filling the box while the member is already
     * reading further down grew it above them: posts moved under their finger and Safari jumped back up.
     */
    test('a late draft leaves a member who scrolled down where they are', async ({ authenticatedPage: page }) => {
        const { content, arrive } = await openWithDraftOnItsWay(page);
        const prompt = page.locator('.bn-composer__prompt').first();
        await expect(prompt).toHaveValue('');

        // Safari does not hold the page still when something above it grows; make every engine behave so.
        await page.addStyleTag({ content: '* { overflow-anchor: none !important; }' });
        const card = page.locator('.bn-post-card').nth(2);
        await card.evaluate((el) => el.scrollIntoView({ block: 'center' }));
        await page.waitForTimeout(300);
        const place = () => card.evaluate((el) => Math.round(el.getBoundingClientRect().top));
        const before = await place();
        await expect(prompt).not.toBeInViewport();

        await arrive();
        expect(Math.abs((await place()) - before), 'the post under the finger did not move').toBeLessThanOrEqual(2);

        // Back at the box, the draft is there.
        await prompt.evaluate((el) => el.scrollIntoView({ block: 'center' }));
        await expect(prompt).toHaveValue(content);
        await page.locator('.bn-composer__draft-discard').first().click();
        await expect.poll(() => draftStored(page, content)).toBe(false);
    });

    test('a late draft never replaces what the member already typed', async ({ authenticatedPage: page }) => {
        const { content, arrive } = await openWithDraftOnItsWay(page);
        const prompt = page.locator('.bn-composer__prompt').first();
        await prompt.fill('Typed before the draft came');
        await arrive();
        await expect(prompt).toHaveValue('Typed before the draft came');
        await page.locator('.bn-composer__draft-discard').first().click();
        await expect.poll(() => draftStored(page, content)).toBe(false);
    });

    test('a late draft fills a box in view and leaves the page where it is', async ({ authenticatedPage: page }) => {
        const { content, arrive } = await openWithDraftOnItsWay(page);
        const prompt = page.locator('.bn-composer__prompt').first();
        await expect(prompt).toBeInViewport();
        const scroll = await page.evaluate(() => window.scrollY);
        await arrive();
        await expect(prompt).toHaveValue(content);
        expect(await page.evaluate(() => window.scrollY), 'no scroll, so an open reaction picker stays').toBe(scroll);
        await page.locator('.bn-composer__draft-discard').first().click();
        await expect.poll(() => draftStored(page, content)).toBe(false);
    });
});
