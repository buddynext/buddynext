import { test, expect } from '@playwright/test';
import { urls } from '../_fixtures/selectors';
import { deleteUserMeta, ensureUser, userId, wp } from '../_fixtures/wp';
import { loginContextAs } from '../_fixtures/spaces-rest';

/**
 * J-887-onboarding-skip-keeps-notification-channels.
 *
 * Covers: cap-onboard-a-new-member-with-a-wizard, cap-see-in-app-notifications-mark-them-read-and-set-preferences
 * Roles: member
 *
 * "Skip for now" on the Notifications step means "leave mine alone", even after a switch on that
 * step was touched. Going on from the same step saves what is on screen.
 */
const LOGIN = 'bn_e2e_channels';
const CHOICE = { email: false, in_app: true, push: false, sound: true };

test.describe('onboarding / notifications step', () => {
    let uid = 0;
    const stored = async (): Promise<Record<string, boolean>> => {
        const out = await wp(['eval', `wp_cache_flush_group( 'user_meta' ); echo 'PREFS:' . wp_json_encode( array_map( 'boolval', (array) get_user_meta( ${uid}, 'bn_channel_prefs', true ) ) );`]);
        return JSON.parse(out.split('PREFS:')[1]);
    };

    test.beforeAll(async () => {
        uid = await ensureUser(LOGIN, `${LOGIN}@example.com`, 'Elena Petrova');
    });
    test.afterAll(async () => {
        const id = await userId(LOGIN);
        if (id > 0) await wp(['user', 'delete', String(id), '--yes']).catch(() => undefined);
    });

    for (const how of ['Skip for now', 'Continue'] as const) {
        test(`J-887 ${how} on the Notifications step`, async ({ browser, baseURL }) => {
            test.setTimeout(90_000); // the wizard is several steps, each saved to the server
            await deleteUserMeta(uid, 'bn_onboarding_complete');
            await deleteUserMeta(uid, 'bn_onboarding_step');
            await wp(['eval', `update_user_meta( ${uid}, 'bn_channel_prefs', json_decode( '${JSON.stringify(CHOICE)}', true ) );`]);
            expect(await stored()).toEqual(CHOICE);

            const member = await loginContextAs(browser, baseURL, LOGIN);
            const page = member.page;
            try {
                await page.goto(urls.onboarding, { waitUntil: 'load' });
                const step = page.locator('.bn-ob-step:has(.bn-ob-channels)');
                for (let i = 0; i < 8 && !(await step.isVisible()); i++) {
                    const now = page.locator('.bn-ob-step:not([hidden])').first();
                    const n = await now.getAttribute('data-step');
                    await now.getByRole('button', { name: 'Skip for now' }).click();
                    await expect(page.locator(`.bn-ob-step[data-step="${n}"]`)).toBeHidden();
                }
                await expect(step).toBeVisible();
                const email = step.locator('[data-channel="email"]');
                await expect(email, 'the step opens on what the member chose').not.toBeChecked();
                await email.click({ force: true });
                await expect(email).toBeChecked();

                const done = page.waitForResponse((r) => r.url().includes('/me/onboarding/complete') && r.request().method() === 'POST');
                if (how === 'Skip for now') await step.getByRole('button', { name: how }).click();
                else await step.locator('[data-variant="primary"]').click();
                // An add-on (a plan step) can follow; the wizard then ends there, sending the same choices.
                const after = page.locator('.bn-ob-step:visible:not(:has(.bn-ob-channels)) [data-wp-on--click="actions.finish"]');
                await Promise.race([done, after.waitFor({ state: 'visible' })]);
                if (await after.isVisible()) await after.click();
                expect((await done).status()).toBe(200);
                expect(await stored()).toEqual(how === 'Continue' ? { ...CHOICE, email: true } : CHOICE);
            } finally {
                await member.ctx.close();
            }
        });
    }
});
