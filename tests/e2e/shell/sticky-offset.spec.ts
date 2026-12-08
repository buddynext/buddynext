import { test, expect } from '../_fixtures/auth.fixture';

/**
 * J-829 sticky rails pin below a theme's sticky header.
 *
 * Roles: member
 *
 * A theme with a sticky header sets --bn-topbar-h to the header's height (BuddyNext maps it
 * for Reign and BuddyX). After a scroll, the left rail's top sits at that height plus the
 * admin bar, and the right rail pins below it or, when taller than the screen, keeps its
 * last card in view. The height is set on the page, so the check does not depend on the
 * active theme. Desktop project only (the rails are hidden on a phone).
 */

const HEADER = 90;

test('J-829 the rails pin below the header height after a scroll', async ({ authenticatedPage: page }, info) => {
    test.skip(info.project.name !== 'desktop', 'Desktop project only.');
    await page.goto('/activity/', { waitUntil: 'domcontentloaded' });
    await page.locator('.bn-app__rail').waitFor();

    const got = await page.evaluate(async (h) => {
        document.body.style.setProperty('--bn-topbar-h', h + 'px');
        window.dispatchEvent(new Event('resize'));
        window.scrollTo(0, 1500);
        await new Promise((r) => setTimeout(r, 400));
        const bar = document.getElementById('wpadminbar');
        const right = document.querySelector('.bn-app__right') as HTMLElement | null;
        const rr = right?.getBoundingClientRect();
        return {
            bar: bar ? bar.offsetHeight : 0,
            railTop: Math.round(document.querySelector('.bn-app__rail')!.getBoundingClientRect().top),
            right: rr ? { top: Math.round(rr.top), bottom: Math.round(rr.bottom), height: Math.round(rr.height) } : null,
            vh: window.innerHeight,
        };
    }, HEADER);

    expect(got.railTop).toBe(HEADER + got.bar);
    if (got.right) {
        if (got.right.height + HEADER + got.bar + 32 <= got.vh) {
            expect(got.right.top).toBe(HEADER + got.bar + 16);
        } else {
            expect(got.right.bottom).toBeLessThanOrEqual(got.vh);
        }
    }
});
