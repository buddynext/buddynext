import { test, expect } from '../_fixtures/auth.fixture';

/**
 * J-830 the phone tab bar stays opaque on a translucent page.
 *
 * Roles: member
 *
 * A host theme may paint the page translucent (Reign's body is rgba at 0.12), and the page-wash
 * tokens follow it. Content scrolls under the fixed tab bar, so it must paint with the surface
 * token: with every page-wash token set translucent on the page, its background stays fully
 * opaque. Mobile project only (the bar is hidden wider).
 */

test('J-830 the tab bar background is opaque when the page wash is translucent', async ({ authenticatedPage: page }, info) => {
    test.skip(info.project.name !== 'mobile', 'Mobile project only.');
    await page.goto('/activity/', { waitUntil: 'domcontentloaded' });
    const nav = page.locator('.bn-mobile-nav');
    await nav.waitFor();

    const alpha = await page.evaluate(() => {
        for (const el of [document.documentElement, document.body]) {
            for (const t of ['--bn-bg', '--bg', '--bn-canvas', '--canvas']) {
                el.style.setProperty(t, 'rgba(197, 199, 189, 0.12)');
            }
        }
        const bg = getComputedStyle(document.querySelector('.bn-mobile-nav')!).backgroundColor;
        const m = bg.match(/rgba?\(([^)]+)\)/);
        const parts = m ? m[1].split(',').map((p) => parseFloat(p)) : [];
        return parts.length === 4 ? parts[3] : 1;
    });

    expect(alpha).toBe(1);
});
