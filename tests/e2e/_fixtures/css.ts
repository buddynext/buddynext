/**
 * Read what the browser actually paints. A rule that exists in a stylesheet but loses the
 * cascade still fails here, which is the point of asserting computed values.
 */
import type { Locator, Page } from '@playwright/test';

/** Stop transitions and animations so a computed colour is the final one. */
export async function freezeMotion(page: Page): Promise<void> {
    await page.addStyleTag({ content: '*, *::before, *::after { transition: none !important; animation: none !important; }' });
}

/**
 * The computed value of `prop` on the element once a design token is changed on the whole
 * page. An element that draws from the token returns the new colour; one that hard-codes its
 * colour, or draws from another token, does not. The page is put back before returning.
 */
export async function withToken(target: Locator, token: string, value: string, prop: string): Promise<string> {
    return target.evaluate(
        (el, a) => {
            const chain: Array<{ node: HTMLElement; was: string; priority: string }> = [];
            for (let node: HTMLElement | null = el as HTMLElement; node; node = node.parentElement) {
                chain.push({ node, was: node.style.getPropertyValue(a.token), priority: node.style.getPropertyPriority(a.token) });
                node.style.setProperty(a.token, a.value, 'important');
            }
            const out = getComputedStyle(el).getPropertyValue(a.prop);
            chain.forEach((c) => (c.was ? c.node.style.setProperty(a.token, c.was, c.priority) : c.node.style.removeProperty(a.token)));
            return out;
        },
        { token, value, prop }
    );
}

/** A colour no stylesheet uses, so a match can only come from the token. */
export const PROBE = 'rgb(1, 2, 3)';

/** True when the centre of the element is what a click there would reach. */
export async function reachable(target: Locator): Promise<boolean> {
    return target.evaluate((el) => {
        const r = el.getBoundingClientRect();
        const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
        return r.width > 0 && r.left >= 0 && r.right <= document.documentElement.clientWidth + 1 && !!hit && (hit === el || el.contains(hit));
    });
}
