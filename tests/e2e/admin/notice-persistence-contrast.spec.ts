import { test, expect } from '../_fixtures/auth.fixture';
import { wp } from '../_fixtures/wp';
import type { Page } from '@playwright/test';

/**
 * J-833-admin-standing-notices.
 *
 * Admin notice contract: standing notices stay, flashes go, every tone is readable.
 *
 * Covers: cap-sign-in-with-google-facebook-github-discord-or-apple
 * Roles: admin
 *
 * bn-admin-dialogs.js initNotices() used to put a 12s timer on every non-error
 * `.bn-notice`, so a standing warning about current setup (the App Store 4.8
 * "Apple sign-in missing" caution on Members > Registration & Login) removed
 * itself before an owner scrolled to it. Only success is a transient flash now.
 *
 * The warning text also read 2.9:1 on its amber tint; every tone now uses the
 * --bn-*-text ink, measured here in light and dark against WCAG AA 4.5:1.
 */

const REGISTRATION = '/wp-admin/admin.php?page=buddynext-members&tab=registration';
const CATEGORIES_FLASH = '/wp-admin/admin.php?page=buddynext-spaces&subtab=categories&cat_msg=saved';
const APPLE_WARNING = '.bn-notice-warning:has-text("App Store rule 4.8")';

/** Contrast of each notice tone's text on its own background, via a 1px canvas so oklch/color-mix resolve to sRGB. */
async function toneContrast(page: Page): Promise<Record<string, number>> {
    return page.evaluate(() => {
        const ctx = document.createElement('canvas').getContext('2d', { willReadFrequently: true })!;
        const rgb = (c: string): number[] => {
            ctx.clearRect(0, 0, 1, 1);
            ctx.fillStyle = c;
            ctx.fillRect(0, 0, 1, 1);
            return Array.from(ctx.getImageData(0, 0, 1, 1).data.slice(0, 3));
        };
        const lum = (c: number[]): number => {
            const [r, g, b] = c.map((v) => {
                const s = v / 255;
                return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
            });
            return 0.2126 * r + 0.7152 * g + 0.0722 * b;
        };
        const out: Record<string, number> = {};
        const host = document.querySelector('.bn-admin-wrap') ?? document.body;
        for (const tone of ['success', 'error', 'warning', 'info']) {
            const probe = document.createElement('div');
            probe.className = `bn-notice-${tone}`;
            host.appendChild(probe);
            const cs = getComputedStyle(probe);
            const a = lum(rgb(cs.color));
            const b = lum(rgb(cs.backgroundColor));
            out[tone] = Math.round(((Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05)) * 100) / 100;
            probe.remove();
        }
        return out;
    });
}

test.describe('Admin notices', () => {
    let original = '';

    test.beforeAll(async () => {
        // A ready non-Apple provider is what makes the 4.8 warning render.
        original = await wp(['option', 'get', 'buddynext_social_login', '--format=json']).catch(() => ''); // never saved on a new site
        const social = original ? { ...JSON.parse(original) } : {}; // an empty PHP array arrives as [], which keeps no keys
        social.google = { enabled: '1', client_id: 'e2e-google', client_secret: 'e2e-secret' };
        if (social.apple) {
            social.apple.enabled = false;
        }
        await wp(['option', 'update', 'buddynext_social_login', JSON.stringify(social), '--format=json']);
    });

    test.afterAll(async () => {
        if (original) {
            await wp(['option', 'update', 'buddynext_social_login', original, '--format=json']);
        } else {
            await wp(['option', 'delete', 'buddynext_social_login']);
        }
    });

    test('a standing warning is still there after 30s', async ({ authenticatedPage: page }) => {
        test.setTimeout(90_000);
        await page.goto(REGISTRATION, { waitUntil: 'domcontentloaded' });
        const warning = page.locator(APPLE_WARNING);
        await expect(warning).toHaveCount(1);
        // Dismiss is wired (so the owner can still clear it by hand).
        await expect(warning.locator('.bn-notice__dismiss')).toHaveCount(1);
        await page.mouse.move(0, 0);
        await page.waitForTimeout(30_000);
        await expect(warning).toBeVisible();
        // Its "Set up Apple" link takes the notice ink, not the admin blue that read 4.4:1 on amber.
        expect(await warning.locator('a').first().evaluate((a) => getComputedStyle(a).color)).toBe(
            await warning.evaluate((n) => getComputedStyle(n).color)
        );
        if (process.env.BN_SHOT_DIR) {
            await warning.scrollIntoViewIfNeeded();
            await page.screenshot({ path: `${process.env.BN_SHOT_DIR}/apple-warning-30s-${page.viewportSize()?.width}.png` });
        }
    });

    test('a success flash still auto-dismisses', async ({ authenticatedPage: page }) => {
        test.setTimeout(60_000);
        await page.goto(CATEGORIES_FLASH, { waitUntil: 'domcontentloaded' });
        const flash = page.locator('.bn-notice-success:has-text("Category saved.")');
        await expect(flash).toHaveCount(1);
        await page.mouse.move(0, 0);
        await expect(flash).toHaveCount(0, { timeout: 20_000 });
    });

    test('every notice tone meets 4.5:1 in light and dark', async ({ authenticatedPage: page }) => {
        await page.goto(REGISTRATION, { waitUntil: 'domcontentloaded' });
        const light = await toneContrast(page);
        await page.evaluate(() => document.documentElement.setAttribute('data-bn-theme', 'dark'));
        const dark = await toneContrast(page);
        console.log('notice contrast', JSON.stringify({ light, dark }));
        for (const [mode, ratios] of Object.entries({ light, dark })) {
            for (const [tone, ratio] of Object.entries(ratios)) {
                expect(ratio, `${mode} ${tone}`).toBeGreaterThanOrEqual(4.5);
            }
        }
    });
});
