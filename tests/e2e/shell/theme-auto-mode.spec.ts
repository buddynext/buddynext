import { test, expect } from '../_fixtures/auth.fixture';
import { urls } from '../_fixtures/selectors';

/**
 * J-884-auto-colour-mode-follows-the-theme.
 *
 * Covers: cap-work-on-a-phone-across-the-whole-front-end-not-just-admin
 * Roles: member
 *
 * "Match the theme" means the host theme first, the device only when the theme itself follows
 * it. Following the device on a theme that says nothing painted a dark community inside a light
 * page. The host's own markup is changed in the browser, so no setting changes.
 */
type Case = { name: string; dataTheme?: string; meta?: string; device: 'light' | 'dark'; want: 'light' | 'dark' };

const CASES: Case[] = [
    { name: 'a theme that says nothing stays light on a dark device', device: 'dark', want: 'light' },
    { name: 'a light theme stays light on a dark device', dataTheme: 'light', device: 'dark', want: 'light' },
    { name: 'a dark theme stays dark on a light device', dataTheme: 'dark', device: 'light', want: 'dark' },
    { name: 'a theme that follows the device goes dark with it', meta: 'light dark', device: 'dark', want: 'dark' },
    { name: 'a theme that follows the device stays light with it', meta: 'light dark', device: 'light', want: 'light' },
];

test.describe('shell / auto colour mode', () => {
    test.use({ serviceWorkers: 'block' }); // the script has to pass through the route below
    for (const c of CASES) {
        test(`J-884 ${c.name}`, async ({ authenticatedPage: page }) => {
            await page.emulateMedia({ colorScheme: c.device });
            // The member's own choice, as the Appearance tab stores it.
            await page.addInitScript(() => localStorage.setItem('bn_theme', 'auto'));
            // Dress the page as that host just before BuddyNext's colour script reads it. Reign stamps
            // its own mode from script, so it is undone here and kept out.
            const host =
                `(() => { const r = document.documentElement; r.removeAttribute('data-bx-mode'); r.removeAttribute('data-theme');` +
                ` const set = r.setAttribute; r.setAttribute = function (n) { if (n !== 'data-bx-mode') set.apply(this, arguments); };` +
                ` window.addEventListener('bx:color-mode-change', (e) => e.stopImmediatePropagation(), true);` +
                ` document.querySelectorAll('meta[name="color-scheme"]').forEach((m) => m.remove());` +
                (c.dataTheme ? ` r.setAttribute('data-theme', '${c.dataTheme}');` : '') +
                (c.meta ? ` document.head.insertAdjacentHTML('afterbegin', '<meta name="color-scheme" content="${c.meta}">');` : '') +
                ` })();\n`;
            let dressed = 0;
            await page.route(/\/shell\/font-scale(\.min)?\.js/, async (route) => {
                const res = await route.fetch();
                dressed++;
                await route.fulfill({ response: res, body: host + (await res.text()) });
            });
            await page.goto(urls.settingsAppearance, { waitUntil: 'load' });
            expect(dressed, 'the host was set up').toBeGreaterThan(0);

            await expect(page.locator('html')).toHaveAttribute('data-bn-theme', c.want);
            // What the browser draws from it: menus, pickers and scrollbars. (The card colour is no
            // evidence here: on Reign it comes from Reign's own palette, which this host is not.)
            const scheme = await page.evaluate(() => getComputedStyle(document.documentElement).colorScheme);
            if (c.want === 'dark') expect(scheme).toBe('dark');
            else expect(scheme).not.toBe('dark');
        });
    }
});
