import { test, expect } from '../_fixtures/auth.fixture';
import { freezeMotion, PROBE, withToken } from '../_fixtures/css';
import { urls } from '../_fixtures/selectors';

/**
 * J-882-shared-look-across-screens.
 *
 * Covers: cap-work-on-a-phone-across-the-whole-front-end-not-just-admin
 * Roles: member, anon
 *
 * The same control, heading or brand panel looks the same wherever a member meets it.
 */
test.describe('shell / shared look', () => {
    test('J-882 the sign-in panel takes its colour from the brand accent', async ({ browser, baseURL }, info) => {
        test.skip(info.project.name === 'mobile', 'The side panel is not shown on a phone.');
        const ctx = await browser.newContext({ baseURL, viewport: { width: 1440, height: 900 } });
        try {
            const page = await ctx.newPage();
            await page.goto(urls.login, { waitUntil: 'load' });
            const aside = page.locator('.bn-auth-aside');
            await expect(aside).toBeVisible();
            // The words are white on any brand; only the paint behind them is measured.
            await page.addStyleTag({ content: '.bn-auth-aside > * { visibility: hidden !important; }' });
            const mean = async (accent: string): Promise<number[]> => {
                await page.evaluate((a) => document.documentElement.style.setProperty('--bn-accent', a, 'important'), accent);
                const shot = (await aside.screenshot()).toString('base64');
                return page.evaluate(async (b64) => {
                    const img = new Image();
                    img.src = `data:image/png;base64,${b64}`;
                    await img.decode();
                    const c = document.createElement('canvas');
                    c.width = c.height = 32;
                    const x = c.getContext('2d')!;
                    x.drawImage(img, 0, 0, 32, 32);
                    const d = x.getImageData(0, 0, 32, 32).data;
                    const sum = [0, 0, 0];
                    for (let i = 0; i < d.length; i += 4) [0, 1, 2].forEach((k) => (sum[k] += d[i + k]));
                    return sum.map((v) => Math.round(v / 1024));
                }, shot);
            };
            const red = await mean('#d01818');
            const green = await mean('#108a10');
            expect(red[0], `red brand painted ${red}`).toBeGreaterThan(Math.max(red[1], red[2]) + 25);
            expect(green[1], `green brand painted ${green}`).toBeGreaterThan(Math.max(green[0], green[2]) + 25);
        } finally {
            await ctx.close();
        }
    });

    test('J-882 outlined controls all draw the control edge', async ({ authenticatedPage: page }) => {
        const edge = async (selector: string): Promise<void> => {
            const el = page.locator(selector).first();
            await expect(el, `${selector} is on the page`).toBeAttached();
            expect.soft(await withToken(el, '--bn-line-control', PROBE, 'border-top-color'), `${selector} edge`).toBe(PROBE);
            expect(await el.evaluate((e) => getComputedStyle(e).borderTopStyle), `${selector} has an edge`).not.toBe('none');
        };
        await page.goto(urls.feed, { waitUntil: 'domcontentloaded' });
        await freezeMotion(page);
        await edge('.bn-composer__poll-option');
        // On a phone the audience is a line of text with no edge.
        if (page.viewportSize()!.width > 640) await edge('.bn-composer__privacy-chip');

        await page.goto(urls.members, { waitUntil: 'domcontentloaded' });
        await freezeMotion(page);
        await edge('.bn-page-btn:not(.current):not([aria-current="page"]):not(.dots)');
        await edge('.bn-app select.bn-select');
        await edge('.bn-app .bn-btn[data-variant="secondary"]');

        await page.goto(urls.memberEdit(process.env.BN_TEST_USER ?? 'varundubey'), { waitUntil: 'domcontentloaded' });
        await freezeMotion(page);
        await edge('.bn-app textarea.bn-textarea');
    });

    test('J-882 page titles share one style, and so do widget headings', async ({ authenticatedPage: page }) => {
        const TITLES = '.bn-section-head__title, .bn-bookmarks__title, .bn-lb-title, .bn-settings__title, .bn-mod-title, .bn-membership-header__title';
        const WIDGETS = '.bn-sidebar-card__header, .bn-widget-title, .bn-notif-sidecard__head, .bn-this-week-stats__title';
        const type = (selector: string) =>
            page.locator(selector).evaluateAll((els) =>
                els.map((e) => {
                    const s = getComputedStyle(e);
                    return { cls: [...e.classList].find((c) => c.startsWith('bn-')) ?? '', type: [s.fontFamily, s.fontSize, s.fontWeight, s.letterSpacing, s.textTransform].join(' | ') };
                })
            );
        const titles = new Map<string, string>();
        const widgets = new Map<string, string>();
        for (const url of [urls.members, urls.settingsAppearance, '/activity/leaderboard/', urls.notifications, '/me/bookmarks/', urls.feed]) {
            await page.goto(url, { waitUntil: 'domcontentloaded' });
            for (const t of await type(TITLES)) titles.set(`${t.cls} on ${url}`, t.type);
            for (const w of await type(WIDGETS)) widgets.set(`${w.cls} on ${url}`, w.type);
        }
        const classes = (m: Map<string, string>): number => new Set([...m.keys()].map((k) => k.split(' ')[0])).size;
        expect(classes(titles), `title classes met: ${[...titles.keys()].join(', ')}`).toBeGreaterThanOrEqual(3);
        expect(classes(widgets), `widget classes met: ${[...widgets.keys()].join(', ')}`).toBeGreaterThanOrEqual(3);
        expect(new Set(titles.values()).size, JSON.stringify([...titles], null, 1)).toBe(1);
        expect(new Set(widgets.values()).size, JSON.stringify([...widgets], null, 1)).toBe(1);
    });

    test('J-882 the Appearance text-size control hugs its options', async ({ authenticatedPage: page }) => {
        await page.goto(urls.settingsAppearance, { waitUntil: 'domcontentloaded' });
        const control = page.locator('.bn-ep-segmented').first();
        await expect(control).toBeVisible();
        const m = await control.evaluate((el) => {
            const buttons = [...el.children].map((c) => c.getBoundingClientRect());
            return {
                control: el.getBoundingClientRect().width,
                options: Math.max(...buttons.map((b) => b.right)) - Math.min(...buttons.map((b) => b.left)),
                column: el.parentElement!.getBoundingClientRect().width,
            };
        });
        // Wide or narrow, the track never runs on past its last option; on a phone the options fill it.
        expect(m.control - m.options, `track ${m.control}px, options ${m.options}px`).toBeLessThanOrEqual(12);
        if (page.viewportSize()!.width > 480) {
            expect(m.control, `track ${m.control}px in a ${m.column}px column`).toBeLessThan(m.column * 0.75);
        }
    });
});
