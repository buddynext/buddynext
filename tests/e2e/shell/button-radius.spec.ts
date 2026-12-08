import { test, expect } from '../_fixtures/auth.fixture';

/**
 * J-831 every BuddyNext button takes one radius, --bn-btn-r.
 *
 * Roles: member
 *
 * A host theme sets its button shape through --bn-btn-r (BuddyX maps its Customizer button
 * radius onto it). With the token set on the page, the composer Post button, its audience
 * chip, small and default .bn-btn variants and Follow buttons on the feed and the member
 * directory all compute that radius. A button that hard-codes its own corners fails here.
 * Pills on purpose, not checked: load-more, the compact Follow beside a post author's name
 * and the hover-card Follow (inline chips, like X's).
 */

const RADIUS = '3px';
const SELECTORS = '.bn-btn, .bn-follow-btn, .bn-composer__privacy-chip, .bn-comment-form__submit';
const PILLS = '.bn-load-more__btn, .bn-post-card__follow *, .bn-hover-card__follow';

for (const path of ['/activity/', '/members/']) {
    test(`J-831 buttons on ${path} follow --bn-btn-r`, async ({ authenticatedPage: page }) => {
        await page.goto(path, { waitUntil: 'domcontentloaded' });
        await page.locator('.bn-app__main').waitFor();

        const off = await page.evaluate(({ r, sel, pills }) => {
            document.body.style.setProperty('--bn-btn-r', r);
            return [...document.querySelectorAll<HTMLElement>(sel)]
                .filter((e) => e.getBoundingClientRect().width > 0 && !e.matches(pills))
                .map((e) => ({ cls: e.className, radius: getComputedStyle(e).borderTopLeftRadius }))
                .filter((b) => b.radius !== r);
        }, { r: RADIUS, sel: SELECTORS, pills: PILLS });

        expect(off).toEqual([]);
    });
}
