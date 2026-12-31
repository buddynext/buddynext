import { test, expect } from '../_fixtures/auth.fixture';
import { snapshotOption, wp } from '../_fixtures/wp';
import { softSkip } from '../_fixtures/precondition';

/**
 * J-63 AI moderation toggle (Pro).
 *
 * Covers: cap-moderate-with-ai
 * Roles: admin
 *
 * The AI moderation controls live on Settings > AI (admin.php?page=buddynext-settings&tab=ai),
 * in the "Review reported content with AI" section. The control under test is
 * `buddynextpro_ai_mod_scan_posts_enabled` ("Also monitor all new posts"), built by
 * `AdminPageBase::render_toggle_row()` as `#bn-toggle-buddynextpro_ai_mod_scan_posts_enabled`.
 *
 * `ai-moderation` depends on the `ai` feature, and the section shows only while both are on, so the
 * harness switches both on itself. The section is inert (not editable) until a provider is
 * connected, so this spec needs a connected provider on the site it runs against.
 */
test.describe('pro / ai moderation', () => {
    test.fixme(process.env.BN_PRO !== '1', 'AI moderation lands in Pro only.');

    let features: Awaited<ReturnType<typeof snapshotOption>> | undefined;

    test.beforeAll(async () => {
        if (process.env.BN_PRO !== '1') {
            return;
        }
        features = await snapshotOption('buddynext_features');
        await wp(['eval', `update_option( 'buddynext_features', array_merge( (array) get_option( 'buddynext_features', array() ), array( 'ai' => true, 'ai-moderation' => true ) ) );`]);
    });

    test.afterAll(async () => {
        await features?.restore();
    });

    test('AI moderation toggle visible in settings', async ({ authenticatedPage: page }, testInfo) => {
        const OPTION = 'buddynextpro_ai_mod_scan_posts_enabled';
        const readOption = async (): Promise<boolean> =>
            (await wp(['eval', `echo get_option( '${OPTION}', false ) ? '1' : '0';`])).trim() === '1';
        const before = await readOption();

        try {
            await page.goto('/wp-admin/admin.php?page=buddynext-settings&tab=ai');
            const toggle = page.locator(`#bn-toggle-${OPTION}`);
            await expect(toggle).toBeVisible();

            // EFFECT (parity): the switch renders the stored option, not a default.
            if (before) {
                await expect(toggle).toBeChecked();
            } else {
                await expect(toggle).not.toBeChecked();
            }

            // No connected provider: the section is locked (inert) by design, so it can only be
            // checked as locked; the save round trip needs a provider.
            const connected =
                (await wp(['eval', 'echo \\BuddyNextPro\\AI\\AiClientBridge::available() ? "1" : "0";'])).trim() === '1';
            if (!connected) {
                await expect(page.locator('.bn-ai-group__body.is-locked', { has: toggle }).last()).toHaveAttribute('inert', '');
                softSkip(testInfo, 'No AI provider connected on this site: the section is locked as designed; save round trip not walked.');
                return;
            }

            // EFFECT: flipping the switch and saving writes the option (options.php),
            // read back from the row, not from the "Settings saved" notice.
            await page.locator('label.bn-toggle', { has: toggle }).click();
            await page.locator('.bn-save-bar button[type="submit"]').first().click();
            await page.waitForLoadState('domcontentloaded');
            await expect.poll(readOption, { timeout: 10_000 }).toBe(!before);
        } finally {
            await wp(['eval', `update_option( '${OPTION}', ${before ? 'true' : 'false'} );`]).catch(() => undefined);
        }
    });
});
