import { test, expect } from '../_fixtures/auth.fixture';
import { urls } from '../_fixtures/selectors';

/**
 * J-883-bottom-bars-cover-nothing.
 *
 * Covers: cap-work-on-a-phone-across-the-whole-front-end-not-just-admin
 * Roles: member
 *
 * The phone tab bar never hides the end of a page, and MediaVerse's chat button never sits on
 * the Save bar or the tab bar.
 */
const overlap = (a: DOMRect, b: DOMRect): boolean => a.left < b.right && b.left < a.right && a.top < b.bottom && b.top < a.bottom;

test.describe('shell / bottom bars', () => {
    test('J-883 the tab bar leaves the end of the page readable on a phone, and no gap on desktop', async ({ authenticatedPage: page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto(urls.settingsAppearance, { waitUntil: 'load' });
        const spacer = page.locator('.bn-mobile-nav-spacer');
        await expect(spacer).toBeAttached();
        expect(await spacer.boundingBox(), 'no spacer on desktop').toBeNull();

        for (const width of [390, 768]) {
            await page.setViewportSize({ width, height: 844 });
            const bar = page.locator('.bn-mobile-nav');
            await expect(bar, `tab bar at ${width}px`).toBeVisible();
            await expect
                .poll(async () => {
                    await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
                    return page.evaluate(() => {
                        const nav = document.querySelector('.bn-mobile-nav')!.getBoundingClientRect();
                        const gap = document.querySelector('.bn-mobile-nav-spacer')!.getBoundingClientRect();
                        // Scrolled to the end, everything above the spacer is above the bar.
                        return { tall: gap.height >= nav.height, clear: gap.top <= nav.top + 1, bar: nav.height > 0 };
                    });
                })
                .toEqual({ tall: true, clear: true, bar: true });
        }
    });

    for (const width of [1440, 390]) {
        test(`J-883 the chat button clears the Save bar${width < 768 ? ' and the tab bar' : ''} at ${width}px`, async ({ authenticatedPage: page }) => {
            await page.setViewportSize({ width, height: 844 });
            for (const url of [urls.settingsNotifications, urls.memberEdit(process.env.BN_TEST_USER ?? 'varundubey')]) {
                await page.goto(url, { waitUntil: 'load' });
                const chat = page.locator('.mvs-chat-trigger');
                test.skip((await chat.count()) === 0, 'MediaVerse chat is off on this site.');
                await expect(chat).toBeVisible();
                if (url === urls.settingsNotifications) {
                    // The bar shows once something is unsaved. Nothing is saved: the test leaves the page.
                    await page.locator('input[data-channel="in_app"]').click({ force: true });
                }
                const save = page.locator('.bn-ep-save-bar').first();
                await expect(save, `${url}: Save bar`).toBeVisible();
                const rects = async () => ({
                    chat: (await chat.evaluate((e) => e.getBoundingClientRect().toJSON())) as DOMRect,
                    save: (await save.evaluate((e) => e.getBoundingClientRect().toJSON())) as DOMRect,
                    nav: (await page.locator('.bn-mobile-nav').evaluate((e) => e.getBoundingClientRect().toJSON())) as DOMRect,
                });
                const r = await rects();
                expect(overlap(r.chat, r.save), `${url}: chat ${JSON.stringify(r.chat)} on Save bar ${JSON.stringify(r.save)}`).toBe(false);
                expect(r.chat.bottom, `${url}: the button sits above the bar, on screen`).toBeLessThanOrEqual(r.save.top + 1);
                expect(r.chat.top).toBeGreaterThanOrEqual(0);
                if (width < 768) {
                    expect(r.nav.height, 'tab bar is showing').toBeGreaterThan(0);
                    expect(overlap(r.chat, r.nav), `${url}: chat on the tab bar`).toBe(false);
                    expect(overlap(r.save, r.nav), `${url}: Save bar on the tab bar`).toBe(false);
                }
            }
        });
    }
});
