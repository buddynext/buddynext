import { test, expect } from '../_fixtures/auth.fixture';

/**
 * J-915-shell-panel-open-pattern.
 *
 * Open-a-panel pattern (shell/panel-cache.js): the notification bell.
 *
 * - no notifications request at page load;
 * - hovering the bell starts exactly one request, and the click reuses it;
 * - the panel never grows between open and filled;
 * - a reopen paints the cached rows at once.
 */
test.describe('shell / panel open pattern', () => {
    test('bell preloads on hover and opens at its final height', async ({ authenticatedPage: page }) => {
        const hits: string[] = [];
        page.on('request', (r) => {
            if (/\/me\/notifications\?/.test(r.url())) {
                hits.push(r.url());
            }
        });
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto('/activity/', { waitUntil: 'networkidle' });
        expect(hits).toHaveLength(0);

        const toggle = page.locator('[data-bn-notif-toggle]').first();
        const panel = page.locator('.bn-notif-panel').first();
        await toggle.hover();
        await expect.poll(() => hits.length).toBe(1);

        await toggle.click();
        const first = (await panel.boundingBox())!.height;
        await expect(panel.locator('.bn-notif-panel__list')).toHaveAttribute('aria-busy', 'false');
        const filled = (await panel.boundingBox())!.height;
        // The loading list holds a full page of rows, so the panel never GROWS when rows arrive
        // (bn-header.css); with fewer than a page of notifications it shrinks to fit them.
        expect(filled - first).toBeLessThanOrEqual(1);
        expect(hits).toHaveLength(1);

        await page.keyboard.press('Escape');
        await toggle.click();
        // Cached rows are there on the first frame of the reopen.
        await expect(panel.locator('.bn-notif-panel__item, .bn-notif-panel__status').first()).toBeVisible({ timeout: 100 });
    });
});
