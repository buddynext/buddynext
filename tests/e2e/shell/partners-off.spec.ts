import { test, expect } from '../_fixtures/auth.fixture';
import { urls } from '../_fixtures/selectors';
import { dbScalar, tablePrefix } from '../_fixtures/wp';
import { activePartners, installPartnerSwitch, setPartnersOff } from '../_fixtures/partners';

/**
 * J-914 the community keeps working when a partner plugin is switched off.
 *
 * Every other partner journey needs its plugin active and skips without it, so nothing
 * covered an owner who turns one off. The main pages are opened with all partners on, with
 * each one off, and with all off. The switch acts on this browser only (_fixtures/partners.ts).
 *
 * Covers: cap-group-content-into-spaces
 * Roles: admin
 */
// WebKit closes the service worker partway through this many page loads and fails the next one.
test.use({ serviceWorkers: 'block' });

test('J-914 the main pages open with partners on, each one off, and all off', async ({ authenticatedPage: page, baseURL }) => {
    const partners = await activePartners();
    test.skip(!partners.length, 'No partner plugin is active on this site.');
    test.setTimeout(240_000);

    const space = await dbScalar(`SELECT slug FROM ${await tablePrefix()}bn_spaces WHERE type='open' ORDER BY id LIMIT 1`);
    const paths = [urls.feed, urls.spaces, urls.members, urls.member(process.env.BN_TEST_USER ?? 'varundubey'), urls.messages, ...(space ? [urls.space(space)] : [])];
    const removeSwitch = installPartnerSwitch('shell');
    const errors: string[] = [];
    let at = '';
    const host = new URL(baseURL as string).host;
    page.on('pageerror', (e) => {
        // WebKit's words for a request to this site that the next page load cancelled; not a script error.
        if (!(e.message.includes(host) && e.message.endsWith('due to access control checks.'))) {
            errors.push(`${at}: ${e.message}`);
        }
    });

    try {
        for (const off of [[], ...partners.map((p) => [p]), partners]) {
            await setPartnersOff(page.context(), baseURL as string, off);
            for (const path of paths) {
                at = `${path} without ${off.join(', ') || 'nothing'}`;
                const res = await page.goto(path);
                expect(res?.status(), at).toBe(200);
                if (off.length) {
                    // Proof the switch worked: a page that still had the partner would pass for nothing.
                    const active = (res?.headers()['x-bn-qa-active'] ?? '').split(/,\s*/); // WebKit adds a space after each comma
                    expect(active, at).toContain('buddynext');
                    expect(active.filter((p) => off.includes(p.replace(/-pro$/, ''))), at).toEqual([]);
                }
                await expect(page.locator('.bn-app').first(), at).toBeVisible();
                await expect(page.locator('body'), at).not.toContainText(/critical error|Fatal error|Warning:|Deprecated:/);
            }
        }
        expect(errors).toEqual([]);
    } finally {
        removeSwitch();
    }
});
