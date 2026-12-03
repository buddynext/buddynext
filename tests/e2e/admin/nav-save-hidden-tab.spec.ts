import { test, expect } from '../_fixtures/auth.fixture';
import { softSkip } from '../_fixtures/precondition';
import { wp } from '../_fixtures/wp';
import { dbSeedingAvailable } from '../_fixtures/db.fixture';

/**
 * J-861-admin-nav-save-unshown-tab.
 *
 * Navigation Save keeps working with a tab the site does not show (card 10569927557).
 *
 * Roles: admin
 *
 * With Reactions off the profile Likes tab is not registered and the editor
 * gives it a "goes last" placeholder. That placeholder grew by 900 on every
 * save, passed the Position field's max on the second save, and from then on
 * the browser refused to submit the one shared form ("invalid form control not
 * focusable", the field sits in a hidden panel). Two saves in a row must both
 * go through and leave the position where it was.
 */
const likesOrder = async (): Promise<string> =>
    (
        await wp([
            'eval',
            `$t = array_column( ( new \\BuddyNext\\Admin\\NavManager() )->get_tabs_for_scope( 'profile' ), 'order', 'slug' ); echo (int) ( $t['likes'] ?? 0 );`,
        ])
    ).trim();

test.describe('admin / navigation  -  save with an unshown tab', () => {
    test('two saves with Reactions off both go through and keep positions', async ({ authenticatedPage: page }, testInfo) => {
        test.setTimeout(180_000); // ~15 WP-CLI calls at ~2s each, for setup, checks and restore.
        if (!dbSeedingAvailable()) {
            softSkip(testInfo, 'Needs WP-CLI to switch Reactions off.');
            return;
        }
        const url = (await wp(['eval', "echo \\BuddyNext\\Admin\\AdminHub::tab_url( 'settings', 'navigation' );"])).trim();
        // A save rewrites every scope, so snapshot them all with the feature switch.
        const options = ['buddynext_features', ...['', '_profile', '_space', '_mobile', '_account'].map((s) => `buddynext_nav_overrides${s}`)];
        const snapshot = new Map<string, string>();
        for (const o of options) {
            snapshot.set(o, await wp(['option', 'get', o, '--format=json']).catch(() => ''));
        }
        await wp(['eval', "$f = (array) get_option( 'buddynext_features', array() ); $f['reactions'] = false; update_option( 'buddynext_features', $f );"]);

        try {
            const before = await likesOrder();
            expect(Number(before), 'Likes has a placeholder row').toBeGreaterThan(0);

            // The customer's steps: switch a Main Navigation item off and save, then back on and save.
            for (const [round, on] of [[1, false], [2, true]] as const) {
                await page.goto(url, { waitUntil: 'domcontentloaded' });
                await page.locator('input[type="checkbox"][name^="bn_nav_visible[main]"]').first().setChecked(on, { force: true });
                await Promise.all([
                    page.waitForURL(/bn_notice=saved/, { timeout: 15000 }),
                    page.locator('#bn-nav-form button[type="submit"]').last().click(),
                ]);
                expect(await likesOrder(), `Likes position unchanged after save ${round}`).toBe(before);
            }

            // Nothing in any (hidden) panel can fail the browser's own validation.
            await page.goto(url, { waitUntil: 'domcontentloaded' });
            const valid = await page.locator('#bn-nav-form').evaluate((f) => (f as HTMLFormElement).checkValidity());
            expect(valid, 'the shared nav form is valid with every scope panel included').toBe(true);
        } finally {
            for (const [o, value] of snapshot) {
                await (value ? wp(['option', 'update', o, value, '--format=json']) : wp(['option', 'delete', o]));
            }
        }
    });
});
