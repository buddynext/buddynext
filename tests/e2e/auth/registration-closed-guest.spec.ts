import { test, expect } from '@playwright/test';
import type { Page } from '@playwright/test';
import { urls } from '../_fixtures/selectors';
import { setRegistrationMode } from '../_fixtures/db.fixture';
import { dbScalar, settleOverlays, snapshotOption, tablePrefix, wp } from '../_fixtures/wp';

/**
 * J-877-registration-closed-guest-offers-login.
 *
 * Covers: cap-register-and-log-in-without-wp-login
 * Roles: anon
 *
 * With registration closed a guest is never offered a door that answers "Registration
 * is closed": no Sign up, Register or Create an account in the header, the guest
 * cards, a hashtag page or the login page; Log in is offered instead. The app is told
 * the real mode. Open again, the offers come back (counterpart).
 *
 * buddynext_reg_mode and users_can_register are snapshotted and restored byte for byte.
 */
const SIGNUP_NAME = /^\s*(sign up|sign up free|register|create an account|create account|join now)\s*$/i;

async function signupOffers(page: Page): Promise<number> {
    const links = page.getByRole('link', { name: SIGNUP_NAME });
    const buttons = page.getByRole('button', { name: SIGNUP_NAME });
    let visible = 0;
    for (const l of [...(await links.all()), ...(await buttons.all())]) {
        if (await l.isVisible()) {
            visible++;
        }
    }
    // A signup URL anywhere a guest can click counts too, whatever its label.
    visible += await page.locator('a[href*="/login/signup"]:visible, a[href*="action=register"]:visible').count();
    return visible;
}

async function appRegisterMode(page: Page): Promise<string> {
    const res = await page.request.get('/wp-json/buddynext/v1/app/config');
    expect(res.status()).toBe(200);
    return String(((await res.json()) as { auth?: { register_mode?: string } }).auth?.register_mode ?? '');
}

test.describe('auth / registration closed (J-877)', () => {
    test.setTimeout(120_000);

    test('J-877 guests see Log in and no sign-up offer while registration is closed', async ({ page }) => {
        const mode = await snapshotOption('buddynext_reg_mode');
        const core = await snapshotOption('users_can_register');
        const tag = `quietharbour${Date.now().toString().slice(-6)}`;
        await settleOverlays(page);
        // A hashtag nobody has posted under yet: its page shows the hero and the empty state.
        await wp(['eval', `buddynext_service( 'hashtags' )->register( '${tag}' );`]);
        try {
            await setRegistrationMode('closed');
            expect(await appRegisterMode(page)).toBe('closed');

            for (const path of [urls.explore, urls.members, urls.hashtag(tag), urls.login]) {
                await page.goto(path, { waitUntil: 'domcontentloaded' });
                expect(await signupOffers(page), `${path} offers a sign-up while registration is closed`).toBe(0);
            }
            // Guest cards and the hashtag page offer Log in instead.
            await page.goto(urls.explore, { waitUntil: 'domcontentloaded' });
            const banner = page.locator('.bn-guest-banner').first();
            await expect(banner).toBeVisible();
            await expect(banner.getByRole('link', { name: 'Log in', exact: true })).toBeVisible();
            await expect(banner).toContainText('Log in to post, follow people and join spaces.');
            await page.goto(urls.hashtag(tag), { waitUntil: 'domcontentloaded' });
            await expect(page.getByRole('link', { name: `Log in to follow #${tag}` })).toBeVisible();
            await expect(page.getByRole('link', { name: 'Log in to post' })).toBeVisible();
            // The sign-up URL itself does not open a form.
            await page.goto(urls.signup, { waitUntil: 'domcontentloaded' });
            await expect(page.locator('#bn-signup-email')).toHaveCount(0);

            // Counterpart: open again, the offers are back.
            await setRegistrationMode('open');
            expect(await appRegisterMode(page)).toBe('open');
            await page.goto(urls.explore, { waitUntil: 'domcontentloaded' });
            await expect(page.locator('.bn-guest-banner').first().getByRole('link', { name: 'Sign up free' })).toBeVisible();
            await page.goto(urls.login, { waitUntil: 'domcontentloaded' });
            expect(await signupOffers(page)).toBeGreaterThan(0);
            await page.goto(urls.hashtag(tag), { waitUntil: 'domcontentloaded' });
            await expect(page.getByRole('link', { name: `Follow #${tag}` })).toHaveAttribute('href', /\/login\/signup/);
        } finally {
            await dbScalar(`DELETE FROM ${await tablePrefix()}bn_hashtags WHERE slug = '${tag}'`).catch(() => '');
            const modeBack = await mode.restore();
            const coreBack = await core.restore();
            expect(modeBack && coreBack, 'registration options left as found').toBe(true);
        }
    });
});
