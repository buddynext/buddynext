import { test, expect, type Page } from '@playwright/test';
import { sel, urls } from '../_fixtures/selectors';
import { seedLoginUser, LOGIN_PASSWORD } from '../_fixtures/db.fixture';
import { settleOverlays, userId, wp } from '../_fixtures/wp';

/**
 * J-885-blocked-rest-keeps-credentials-out-of-urls.
 *
 * Covers: cap-register-and-log-in-without-wp-login
 * Roles: anon
 *
 * A security plugin that blocks the REST API sends each auth form to WordPress's own screen.
 * What the member typed may travel only in a POST body: a URL lands in access logs, browser
 * history and the Referer header.
 */
const LOGIN = 'bn_e2e_blocked';
const NEW_PASSWORD = 'bn-e2e-Blocked-7714!';
const CREDENTIAL_PARAM = /^(user|password|pwd|log|pass1|pass2)$/;

/** Refuse BuddyNext's auth routes the way a firewall does, and record every address requested. */
async function blockRest(page: Page): Promise<{ urls: string[]; blocked: () => number }> {
    const seen: string[] = [];
    let blocked = 0;
    page.on('request', (r) => seen.push(r.url()));
    page.on('framenavigated', (f) => seen.push(f.url()));
    await page.route(/buddynext\/v1\/auth\/(login|register|lost-password|reset-password)(\W|$)/, async (route) => {
        blocked++;
        await route.fulfill({ status: 401, contentType: 'application/json', body: JSON.stringify({ code: 'rest_login_required', message: 'REST API restricted.', data: { status: 401 } }) });
    });
    return { urls: seen, blocked: () => blocked };
}

function expectNoCredentials(seen: string[], typed: string[]): void {
    expect(seen.length).toBeGreaterThan(0);
    for (const raw of seen.filter((u) => u.startsWith('http'))) {
        const url = new URL(raw);
        const params = [...url.searchParams.keys()].filter((k) => CREDENTIAL_PARAM.test(k));
        expect(params, `credential field in ${url.pathname}`).toEqual([]);
        for (const secret of typed) {
            expect(decodeURIComponent(raw.replace(/%(?![0-9a-f]{2})/gi, '%25')).includes(secret), `what was typed is in the address ${url.pathname}`).toBe(false);
        }
    }
}

test.describe('auth / blocked REST fallback', () => {
    test.use({ serviceWorkers: 'block' }); // WebKit: a request the service worker carries never reaches page.route()

    test.beforeEach(async ({ page }) => {
        await seedLoginUser(LOGIN);
        await settleOverlays(page);
    });

    test.afterAll(async () => {
        const id = await userId(LOGIN);
        if (id > 0) await wp(['user', 'delete', String(id), '--yes']).catch(() => undefined);
    });

    test('J-885 a blocked sign-in is posted to WordPress and still signs the member in', async ({ page }) => {
        await page.goto(urls.login, { waitUntil: 'load' });
        const net = await blockRest(page);
        await page.locator('#bn-login-user').fill(LOGIN);
        await page.locator('#bn-login-password').fill(LOGIN_PASSWORD);
        const [handover] = await Promise.all([
            page.waitForRequest((r) => r.isNavigationRequest() && r.url().includes('wp-login.php')),
            page.locator('form:has(#bn-login-user) button[type="submit"]').click(),
        ]);
        expect(net.blocked(), 'the REST sign-in was refused first').toBe(1);
        expect(handover.method()).toBe('POST');
        expect(new URL(handover.url()).search, 'nothing in the query string').toBe('');
        await expect.poll(async () => (await page.context().cookies()).some((c) => c.name.startsWith('wordpress_logged_in'))).toBe(true);
        await page.waitForLoadState('load');
        expectNoCredentials(net.urls, [LOGIN_PASSWORD]);
    });

    test('J-885 a blocked sign-up says so and sends nothing to an address', async ({ page }) => {
        await page.goto(urls.signup, { waitUntil: 'load' });
        const form = page.locator('form:has(#bn-signup-email)');
        test.skip(!(await form.isVisible()), 'Registration is closed on this site.');
        const net = await blockRest(page);
        await form.locator('#bn-signup-email').fill('bn-e2e-blocked@example.com');
        await form.locator('#bn-signup-password').fill(NEW_PASSWORD);
        if (await form.locator('#bn-signup-name').isVisible()) await form.locator('#bn-signup-name').fill('Petra Novak');
        // The other fields do not matter: the block answers before BuddyNext reads any of them.
        await form.evaluate((f: HTMLFormElement) => {
            f.querySelectorAll<HTMLInputElement>('[required]').forEach((i) => (i.required = false));
        });
        const terms = form.locator('input[name="terms_agreed"]');
        if (await terms.isVisible()) await terms.check();
        const challenge = form.locator('#bn-signup-challenge');
        if (await challenge.isVisible()) await challenge.fill('1');
        const radio = form.locator('input[type="radio"][data-bn-reg-field]').first();
        if (await radio.count()) await radio.click({ force: true });
        await form.locator('button[type="submit"]').click();
        await expect(page.getByText(/security settings blocked the community sign-up/).first()).toBeVisible();
        expect(net.blocked()).toBe(1);
        expectNoCredentials(net.urls, [NEW_PASSWORD]);
    });

    test('J-885 a blocked reset hands over the emailed key, never the new password', async ({ page }) => {
        // Step 1: asking for the link.
        await page.goto('/login/reset/', { waitUntil: 'load' });
        const net = await blockRest(page);
        await page.locator('#bn-reset-login').fill(LOGIN);
        const [ask] = await Promise.all([
            page.waitForRequest((r) => r.isNavigationRequest() && r.url().includes('wp-login.php')),
            page.locator('form:has(#bn-reset-login) button[type="submit"]').click(),
        ]);
        expect(ask.method()).toBe('POST');
        expect(ask.url()).not.toContain(LOGIN);
        await page.waitForLoadState('load');

        // Step 2: choosing the new password from the emailed link.
        const key = (await wp(['eval', `echo 'KEY:' . get_password_reset_key( get_user_by( 'login', '${LOGIN}' ) );`])).match(/KEY:(\S+)/)![1];
        await page.goto(`/login/reset/?key=${key}&login=${LOGIN}`, { waitUntil: 'load' });
        await page.locator('#bn-reset-password').fill(NEW_PASSWORD);
        await Promise.all([
            page.waitForURL(/wp-login\.php\?.*action=rp/),
            page.locator('form:has(#bn-reset-password) button[type="submit"]').click(),
        ]);
        await expect(page.locator('#pass1'), "WordPress's own screen takes it from here").toBeAttached();
        expect(net.blocked()).toBe(2);
        expectNoCredentials(net.urls, [NEW_PASSWORD]);
    });
});
