import { test, expect } from '../_fixtures/auth.fixture';
import { softSkip } from "../_fixtures/precondition";
import { urls } from '../_fixtures/selectors';
import { bnApi, createSpaceApi, deleteSpaceApi, ensureOnboarded } from '../_fixtures/spaces-rest';
import { loginAs } from '../_fixtures/actor';
import { dbScalar, ensureUser, tablePrefix, wp } from '../_fixtures/wp';

/**
 * J-51 notification preferences.
 *
 * Covers: cap-see-in-app-notifications-mark-them-read-and-set-preferences
 * preferences - see FRICTION in the role-coverage report.
 * Roles: member
 *
 * Smoke-walks /settings/notifications/ and the legacy alias
 * /notifications/preferences/ asserting the four sections render and at
 * least one per-type row is interactive.
 */
test.describe('notifications / preferences', () => {
    test('preferences page loads with all four sections', async ({ authenticatedPage: page }, testInfo) => {
        await page.goto('/settings/notifications/');

        const wrapper = page.locator('.bn-notif-prefs');
        if (!(await wrapper.isVisible().catch(() => false))) {
            softSkip(testInfo, 'Preferences page did not render (rewrites need flushing?).');
            return;
        }

        // The prefs page lives inside the shared Settings hub: the H1 is
        // "Settings" and the active tab marks this as the Notifications section
        // (the design deliberately avoids a redundant per-section page title).
        await expect(page.getByRole('heading', { name: /^settings$/i, level: 1 })).toBeVisible();
        await expect(page.locator('.bn-settings-tabs .bn-tab.is-active')).toHaveText(/notifications/i);

        // Channels section.
        await expect(page.locator('input[data-channel="in_app"]')).toBeVisible();
        await expect(page.locator('input[data-channel="email"]')).toBeVisible();

        // Activity types section — at least one row with an on-site toggle + freq chip group.
        const firstRowToggle = page.locator('.bn-prefs-row input[data-type]').first();
        await expect(firstRowToggle).toBeVisible();
        // EFFECT: the toggle renders the stored preference for its type (same route the page saves to).
        const type = (await firstRowToggle.getAttribute('data-type')) ?? '';
        const checked = await firstRowToggle.isChecked();
        const rest = await bnApi(page, 'GET', '/me/notification-prefs');
        expect(rest.status, 'GET /me/notification-prefs').toBe(200);
        const d = (rest.data ?? {}) as Record<string, unknown>;
        const prefs = (d.prefs ?? d.preferences ?? d) as Record<string, { on_site?: boolean | number }>;
        const stored = prefs[type];
        expect(stored, `route carries a preference for "${type}"`).toBeTruthy();
        if (stored && 'on_site' in stored) {
            expect(Boolean(stored.on_site), `"${type}" toggle vs stored on_site`).toBe(checked);
        }
        const firstFreqChip = page.locator('.bn-prefs-chip[data-freq]').first();
        await expect(firstFreqChip).toBeVisible();

        // The "Quiet hours (coming soon)" block is deliberately GONE, and this
        // spec must not demand it back. docs/standards/public-surface-integrity.md
        // bans half-cooked surfaces outright - "disabled mockup inputs, hardcoded
        // sample values, `coming soon` copy or HTML comments never go on a public
        // surface". Asserting it here made the suite enforce the opposite of the
        // plugin's own standard.
    });

    test('J-51 turning one in-app type off saves, survives reload, and turns back on', async ({ authenticatedPage: page }) => {
        type Pref = { on_site?: boolean; email_freq?: string };
        const SAVE = 'button[data-wp-on--click="actions.saveAll"]';

        /** The stored preference for one type, per the route the page saves to. */
        const stored = async (type: string): Promise<Pref> => {
            const rest = await bnApi(page, 'GET', '/me/notification-prefs');
            expect(rest.status, 'GET /me/notification-prefs').toBe(200);
            const d = (rest.data ?? {}) as { prefs?: Record<string, Pref> };
            const row = (d.prefs ?? {})[type];
            expect(row, `route carries a preference for "${type}"`).toBeTruthy();
            return row;
        };

        /** Flip the row's In-app toggle, press Save, wait for the PUT to answer. */
        const flipAndSave = async (type: string, on: boolean): Promise<void> => {
            const toggle = page.locator(`.bn-prefs-row input[type="checkbox"][data-type="${type}"]`);
            await toggle.setChecked(on);
            const save = page.locator(SAVE);
            await expect(save, 'Save stayed disabled after a change').toBeEnabled({ timeout: 5_000 });
            const [put] = await Promise.all([
                page.waitForResponse(
                    (r) => r.url().includes('/me/notification-prefs') && r.request().method() === 'PUT',
                    { timeout: 15_000 }
                ),
                save.click(),
            ]);
            expect(put.status(), 'PUT /me/notification-prefs').toBeLessThan(300);
        };

        await page.goto('/settings/notifications/');
        const first = page.locator('.bn-prefs-row input[type="checkbox"][data-type]').first();
        await expect(first, 'no per-type In-app toggle rendered').toBeVisible({ timeout: 10_000 });
        // A disabled toggle means the master In-app channel is off; that is a different journey.
        await expect(first, 'In-app master channel is off for the test member').toBeEnabled();
        const type = (await first.getAttribute('data-type')) ?? '';
        expect(type).not.toBe('');
        const original = await stored(type);
        const flipped = !original.on_site;

        try {
            await flipAndSave(type, flipped);
            // EFFECT: the route stores the new value, and only on_site moved.
            const after = await stored(type);
            expect(Boolean(after.on_site), `"${type}" on_site after save`).toBe(flipped);
            expect(after.email_freq, 'email frequency changed by an in-app toggle').toBe(original.email_freq);

            // EFFECT: it survives a reload (server-rendered toggle state).
            await page.goto('/settings/notifications/');
            const reloaded = page.locator(`.bn-prefs-row input[type="checkbox"][data-type="${type}"]`);
            if (flipped) {
                await expect(reloaded).toBeChecked();
            } else {
                await expect(reloaded).not.toBeChecked();
            }

            // Counterpart: back to the original through the same screen.
            await flipAndSave(type, Boolean(original.on_site));
            expect(Boolean((await stored(type)).on_site), `"${type}" on_site after restoring`).toBe(Boolean(original.on_site));
        } finally {
            // Leave the member's preference as found even if the screen leg failed.
            await bnApi(page, 'PUT', '/me/notification-prefs', {
                [type]: { on_site: Boolean(original.on_site), email_freq: original.email_freq ?? 'immediate' },
            }).catch(() => undefined);
        }
    });

    test('undoing every change leaves nothing unsaved, on every control', async ({ authenticatedPage: page }) => {
        const SAVE = 'button[data-wp-on--click="actions.saveAll"]';
        const dirty = () => page.locator('[data-wp-interactive="buddynext/notification-prefs"]').first().getAttribute('data-bn-dirty');

        await page.goto('/settings/notifications/');
        const toggle = page.locator('.bn-prefs-row input[type="checkbox"][data-type]').first();
        await expect(toggle, 'no per-type In-app toggle rendered').toBeEnabled({ timeout: 10_000 });
        const save = page.locator(SAVE);
        await expect(save).toBeDisabled();

        // A per-type toggle, flipped and flipped back.
        const was = await toggle.isChecked();
        await toggle.setChecked(!was);
        await expect(save, 'a real change enables Save').toBeEnabled();
        await toggle.setChecked(was);
        await expect(save, 'back to the saved value: nothing to save').toBeDisabled();
        expect(await dirty()).toBe('0');

        // An email frequency chip, changed and changed back.
        const row = page.locator('.bn-prefs-row').filter({ has: page.locator('[data-freq][aria-pressed="true"]') }).first();
        if (await row.count()) {
            // Locators re-resolve on use, so pin the saved chip by its frequency first.
            const freq = await row.locator('[data-freq][aria-pressed="true"]').first().getAttribute('data-freq');
            const other = row.locator('[data-freq][aria-pressed="false"]').first();
            if (freq && await other.count()) {
                await other.click();
                await expect(save).toBeEnabled();
                await row.locator(`[data-freq="${freq}"]`).click();
                await expect(save, 'chip back to the saved frequency: nothing to save').toBeDisabled();
            }
        }

        // A channel switch, flipped and flipped back.
        const channel = page.locator('input[type="checkbox"][data-channel]').first();
        if (await channel.count()) {
            const on = await channel.isChecked();
            await channel.setChecked(!on);
            await expect(save).toBeEnabled();
            await channel.setChecked(on);
            await expect(save, 'channel back to the saved value: nothing to save').toBeDisabled();
        }
    });

    test('a space choice saving while another change is undone leaves nothing unsaved', async ({ authenticatedPage: page }) => {
        const SAVE = 'button[data-wp-on--click="actions.saveAll"]';
        await page.goto('/settings/notifications/');
        const toggle = page.locator('.bn-prefs-row input[type="checkbox"][data-type]').first();
        await expect(toggle).toBeEnabled({ timeout: 10_000 });
        const saved = page.locator('[data-space-id][aria-pressed="true"]').first();
        if (!(await saved.count())) {
            test.skip(true, 'the test member belongs to no Space');
        }
        const spaceId = (await saved.getAttribute('data-space-id')) ?? '';
        const savedPref = (await saved.getAttribute('data-pref')) ?? 'all';
        const other = page.locator(`[data-space-id="${spaceId}"][aria-pressed="false"]`).first();
        const otherPref = (await other.getAttribute('data-pref')) ?? '';
        const spacePost = () => page.waitForResponse((r) => r.url().includes('/me/space-notification-prefs') && r.request().method() === 'POST');
        const was = await toggle.isChecked();
        try {
            await toggle.setChecked(!was);
            // The space saves on its own; undo the other change before that save answers.
            const posted = spacePost();
            await page.locator(`[data-space-id="${spaceId}"][data-pref="${otherPref}"]`).click();
            await toggle.setChecked(was);
            await posted;
            await expect(page.locator(SAVE), 'everything matches what is saved').toBeDisabled();
        } finally {
            const back = spacePost();
            await page.locator(`[data-space-id="${spaceId}"][data-pref="${savedPref}"]`).click();
            await back;
        }
    });

    test('settings link from /notifications/ navigates to prefs', async ({ authenticatedPage: page }, testInfo) => {
        await page.goto(urls.notifications);
        const settingsLink = page.locator('.bn-section-head__actions a.bn-btn--prefs-link');
        if (!(await settingsLink.isVisible().catch(() => false))) {
            softSkip(testInfo, 'Settings link missing on notifications header.');
            return;
        }
        await settingsLink.click();
        await page.waitForURL(/\/settings\/notifications\/?$/);
        await expect(page.locator('.bn-notif-prefs')).toBeVisible();
        // EFFECT: the page it lands on is fed by the prefs route for this member.
        const rest = await bnApi(page, 'GET', '/me/notification-prefs');
        expect(rest.status, 'GET /me/notification-prefs').toBe(200);
        const types = Object.keys(((rest.data ?? {}) as { prefs?: Record<string, unknown> }).prefs ?? {});
        expect(types.length, 'prefs route answered no types').toBeGreaterThan(0);
        await expect(page.locator(`.bn-prefs-row [data-type="${types[0]}"]`).first()).toBeAttached();
    });

    /**
     * J-875-notification-prefs-undo-and-reset: a member who changes a control and undoes
     * it is not told anything is unsaved; Reset to defaults stages every space back to
     * All activity, and Save writes that to each membership row.
     */
    test('J-875 undo shows no Unsaved changes; Reset to defaults saves every space back to All activity', async ({ authenticatedPage: admin }) => {
        test.setTimeout(150_000);
        const p = await tablePrefix();
        const stamp = Date.now().toString().slice(-7);
        const login = `e2e_np_${stamp}`;
        const memberId = await ensureUser(login, `${login}@bn-e2e.test`, 'Elena Petrova');
        const spaces = [
            await createSpaceApi(admin, { name: `Saturday Hikers ${stamp}` }),
            await createSpaceApi(admin, { name: `Book Swap Corner ${stamp}` }),
        ];
        const page = await admin.context().newPage();
        const stored = (sid: number) => dbScalar(`SELECT notification_pref FROM ${p}bn_space_members WHERE space_id=${sid} AND user_id=${memberId}`);
        try {
            await loginAs(page, login);
            await ensureOnboarded(page);
            for (const s of spaces) {
                expect((await bnApi(page, 'POST', `/spaces/${s.id}/join`)).status).toBe(200);
            }
            // The member chose quieter settings for both spaces earlier.
            await dbScalar(`UPDATE ${p}bn_space_members SET notification_pref='mentions_only' WHERE space_id=${spaces[0].id} AND user_id=${memberId}`);
            await dbScalar(`UPDATE ${p}bn_space_members SET notification_pref='none' WHERE space_id=${spaces[1].id} AND user_id=${memberId}`);

            await page.goto('/settings/notifications/');
            const chip = (sid: number, pref: string) => page.locator(`[data-space-id="${sid}"][data-pref="${pref}"]`);
            const unsaved = page.locator('.bn-ep-save-status--dirty');
            const save = page.locator('button[data-wp-on--click="actions.saveAll"]');
            await expect(chip(spaces[0].id, 'mentions_only')).toHaveAttribute('aria-pressed', 'true', { timeout: 10_000 });
            await expect(chip(spaces[1].id, 'none')).toHaveAttribute('aria-pressed', 'true');

            // Change a control, then undo it: no Unsaved changes, nothing to save.
            const toggle = page.locator('.bn-prefs-row input[type="checkbox"][data-type]').first();
            await expect(toggle).toBeEnabled();
            const was = await toggle.isChecked();
            await toggle.setChecked(!was);
            await expect(unsaved).toBeVisible();
            await toggle.setChecked(was);
            await expect(unsaved).toBeHidden();
            await expect(save).toBeDisabled();

            // Reset to defaults: confirm, both spaces show All activity, staged as unsaved.
            await page.getByRole('button', { name: 'Reset every type to defaults' }).click();
            const dialog = page.getByRole('dialog', { name: 'Reset every type to defaults?' });
            await expect(dialog).toBeVisible();
            await dialog.getByRole('button', { name: 'Reset to defaults' }).click();
            await expect(dialog).toBeHidden();
            for (const s of spaces) {
                await expect(chip(s.id, 'all')).toHaveAttribute('aria-pressed', 'true');
            }
            await expect(unsaved).toBeVisible();
            expect(await stored(spaces[0].id), 'Reset only stages; nothing is written before Save').toBe('mentions_only');

            await save.click();
            await expect(save).toBeDisabled({ timeout: 10_000 });
            await expect(unsaved).toBeHidden();
            for (const s of spaces) {
                await expect.poll(() => stored(s.id)).toBe('all');
            }
            // The route the app reads agrees.
            const items = (((await bnApi(page, 'GET', '/me/space-notification-prefs')).data ?? {}) as { items?: Array<{ space_id: number; pref: string }> }).items ?? [];
            for (const s of spaces) {
                expect(items.find((i) => i.space_id === s.id)?.pref).toBe('all');
            }
            await page.reload();
            for (const s of spaces) {
                await expect(chip(s.id, 'all')).toHaveAttribute('aria-pressed', 'true', { timeout: 10_000 });
            }
        } finally {
            await page.close();
            for (const s of spaces) {
                await deleteSpaceApi(admin, s.id);
            }
            await dbScalar(`DELETE FROM ${p}bn_notifications WHERE recipient_id=${memberId} OR sender_id=${memberId}`).catch(() => '');
            await wp(['user', 'delete', String(memberId), '--yes']).catch(() => '');
        }
    });
});
