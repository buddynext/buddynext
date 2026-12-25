import { test, expect } from '../_fixtures/auth.fixture';

/**
 * J-828 the dark primary button follows the site accent.
 *
 * Roles: member
 *
 * In dark mode the primary button (Post, Follow) is filled from the accent in use, not from
 * BuddyNext's own hue, so a theme or Appearance accent keeps its colour. The label is always
 * white; a light accent is deepened until white reads on it. Guarded with a red accent (the
 * BuddyX default) and a yellow one, each read at 4.5 to 1 or better.
 *
 * The accent and dark mode are set on the page, so the check does not depend on the active
 * theme. Desktop project only.
 */

type Read = { bg: number[]; fg: number[] };

async function readPrimary(page: import('@playwright/test').Page, accent: string): Promise<Read> {
    return page.evaluate((acc) => {
        const html = document.documentElement;
        html.setAttribute('data-bn-theme', 'dark');
        html.style.setProperty('--bn-accent', acc);
        document.body.style.setProperty('--bn-accent', acc);
        const btn = document.querySelector('.bn-btn[data-variant="primary"]') as HTMLElement;
        const canvas = document.createElement('canvas');
        canvas.width = 1;
        canvas.height = 1;
        const ctx = canvas.getContext('2d', { willReadFrequently: true })!;
        const rgb = (css: string): number[] => {
            ctx.clearRect(0, 0, 1, 1);
            ctx.fillStyle = '#000';
            ctx.fillStyle = css;
            ctx.fillRect(0, 0, 1, 1);
            return [...ctx.getImageData(0, 0, 1, 1).data].slice(0, 3);
        };
        const cs = getComputedStyle(btn);
        return { bg: rgb(cs.backgroundColor), fg: rgb(cs.color) };
    }, accent);
}

function ratio(a: number[], b: number[]): number {
    const lum = (c: number[]) => {
        const [r, g, bl] = c.map((v) => {
            const s = v / 255;
            return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
        });
        return 0.2126 * r + 0.7152 * g + 0.0722 * bl;
    };
    const [hi, lo] = [lum(a), lum(b)].sort((x, y) => y - x);
    return (hi + 0.05) / (lo + 0.05);
}

test.describe('dark primary button', () => {
    test.beforeEach(async ({ authenticatedPage: page }, info) => {
        test.skip(info.project.name !== 'desktop', 'Desktop project only.');
        await page.goto('/activity/', { waitUntil: 'domcontentloaded' });
        await page.locator('.bn-btn[data-variant="primary"]').first().waitFor({ state: 'attached' });
    });

    test('J-828 a red accent stays red with a readable white label', async ({ authenticatedPage: page }) => {
        const { bg, fg } = await readPrimary(page, '#ef5455');
        expect(bg[0], `fill ${bg} is not red`).toBeGreaterThan(bg[2] + 40);
        expect(Math.min(...fg), `label ${fg} is not white`).toBeGreaterThan(200);
        expect(ratio(bg, fg)).toBeGreaterThanOrEqual(4.5);
    });

    test('J-828 a yellow accent is deepened, keeps its hue and has a white label', async ({ authenticatedPage: page }) => {
        const { bg, fg } = await readPrimary(page, '#ffd400');
        expect(Math.min(bg[0], bg[1]), `fill ${bg} is not yellow`).toBeGreaterThan(bg[2] + 40);
        expect(Math.min(...fg), `label ${fg} is not white`).toBeGreaterThan(200);
        expect(ratio(bg, fg)).toBeGreaterThanOrEqual(4.5);
    });
});
