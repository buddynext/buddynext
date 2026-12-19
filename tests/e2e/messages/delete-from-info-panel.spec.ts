import { test, expect } from '../_fixtures/auth.fixture';
import { urls } from '../_fixtures/selectors';
import { loginAs } from '../_fixtures/actor';
import { ensureOnboarded } from '../_fixtures/spaces-rest';
import { dbScalar, ensureUser, tablePrefix, wp } from '../_fixtures/wp';
import { deleteConversations, messagingAvailable, seedDirectConversation } from '../_fixtures/messages';

/**
 * J-899-messages-delete-from-info-panel.
 *
 * Covers: cap-integrate-with-wbcom-plugins
 * Roles: member
 *
 * A member deletes a conversation from Conversation info > Delete conversation.
 *
 * EFFECT (not presence):
 * - the "Delete conversation?" confirm is the top layer: the info panel closes, and
 *   the confirm's Delete button takes a real click (before the fix the panel covered it);
 * - Delete sends one DELETE that succeeds and lands the member on the inbox;
 * - the thread is gone from the member's own list, while the other member still has it.
 *
 * Throwaway members and their conversation; all removed in `finally`.
 */
test.describe('messages / delete a conversation from its info panel (J-899)', () => {
    test.setTimeout(120_000);

    test.beforeAll(async () => {
        test.skip(!(await messagingAvailable()), 'J-899 needs direct messaging (WPMediaVerse) active on this site.');
    });

    test('J-899 the delete confirm opened from the info panel is on top and deletes the thread', async ({ page }) => {
        const stamp = Date.now().toString().slice(-7);
        const p = await tablePrefix();
        const logins = { a: `e2e_dmdel_a_${stamp}`, b: `e2e_dmdel_b_${stamp}` };
        const a = await ensureUser(logins.a, `${logins.a}@bn-e2e.test`, 'Priya Natarajan');
        const b = await ensureUser(logins.b, `${logins.b}@bn-e2e.test`, 'Tomas Lindqvist');
        const convs: number[] = [];

        try {
            const conv = await seedDirectConversation(a, b, `See you at the market on Saturday ${stamp}`, 1);
            convs.push(conv);

            await loginAs(page, logins.a);
            await ensureOnboarded(page);
            await page.goto(`${urls.messages}?conversation=${conv}`, { waitUntil: 'domcontentloaded' });

            await page.getByRole('button', { name: 'Conversation info' }).first().click();
            const info = page.getByRole('dialog', { name: 'Conversation info' });
            await expect(info).toBeVisible();
            await info.getByRole('button', { name: 'Delete conversation' }).click();

            const confirm = page.getByRole('dialog', { name: 'Delete conversation?' });
            await expect(confirm).toBeVisible();
            await expect(info, 'the info panel hands off to the confirm').toBeHidden();

            const deleted = page.waitForResponse((r) => new RegExp(`/conversations/${conv}(\\?|$)`).test(r.url()) && r.request().method() === 'DELETE');
            // A real click: Playwright refuses it if another layer covers the button.
            await confirm.getByRole('button', { name: 'Delete', exact: true }).click({ timeout: 5_000 });
            expect((await deleted).ok()).toBe(true);
            await page.waitForURL((u) => !u.searchParams.has('conversation'), { timeout: 10_000 });

            await expect(page.locator(`.bn-dm-rail__list [data-conv-id="${conv}"]`)).toHaveCount(0);

            // The other member keeps their copy.
            await loginAs(page, logins.b);
            await ensureOnboarded(page);
            await page.goto(urls.messages, { waitUntil: 'domcontentloaded' });
            await expect(page.locator(`.bn-dm-rail__list [data-conv-id="${conv}"]`)).toBeVisible({ timeout: 10_000 });
        } finally {
            await deleteConversations(convs);
            await dbScalar(`DELETE FROM ${p}bn_notifications WHERE recipient_id IN (${a},${b}) OR sender_id IN (${a},${b})`).catch(() => '');
            await wp(['user', 'delete', String(a), String(b), '--yes']).catch(() => '');
        }
    });
});
