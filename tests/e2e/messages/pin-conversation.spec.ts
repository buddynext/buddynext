import { test, expect } from '../_fixtures/auth.fixture';
import type { Page } from '@playwright/test';
import { urls } from '../_fixtures/selectors';
import { loginAs } from '../_fixtures/actor';
import { ensureOnboarded } from '../_fixtures/spaces-rest';
import { dbCount, dbScalar, ensureUser, tablePrefix, wp } from '../_fixtures/wp';
import { deleteConversations, messagingAvailable, seedDirectConversation } from '../_fixtures/messages';

/**
 * J-871-messages-pin-conversation.
 *
 * Covers: cap-integrate-with-wbcom-plugins
 * Roles: member
 *
 * A member pins a conversation from its info panel. The pin is theirs alone.
 *
 * EFFECT (not presence):
 * - before: the newer conversation is first in the rail, no Pinned section;
 * - Pin: the participant row's is_pinned flips to 1 for THIS member only, the older
 *   conversation moves to the top under a Pinned header and stays there after reload;
 * - the other member's list is unaffected: no Pinned section, and their flag is 0;
 * - Unpin: the flag is 0 again and the original order (newest first) comes back.
 *
 * Throwaway members and their two conversations; all removed in `finally`.
 */
test.describe('messages / pin a conversation (J-871)', () => {
    test.setTimeout(150_000);

    test.beforeAll(async () => {
        test.skip(!(await messagingAvailable()), 'J-871 needs direct messaging (WPMediaVerse) active on this site.');
    });

    test('J-871 pin moves a conversation to the top for its member only; unpin restores the order', async ({ page }) => {
        const stamp = Date.now().toString().slice(-7);
        const p = await tablePrefix();
        const logins = { a: `e2e_pin_a_${stamp}`, b: `e2e_pin_b_${stamp}`, c: `e2e_pin_c_${stamp}` };
        const a = await ensureUser(logins.a, `${logins.a}@bn-e2e.test`, 'Hannah Becker');
        const b = await ensureUser(logins.b, `${logins.b}@bn-e2e.test`, 'Ravi Menon');
        const c = await ensureUser(logins.c, `${logins.c}@bn-e2e.test`, 'Lucia Ferreira');
        const convs: number[] = [];

        // Two active 1:1 threads for A: with B (older) and with C (newer).
        const seed = async (other: number, text: string, hoursAgo: number): Promise<number> => {
            const id = await seedDirectConversation(a, other, text, hoursAgo);
            convs.push(id);
            return id;
        };
        const pinFlag = (conv: number, user: number) =>
            dbCount(`SELECT is_pinned FROM ${p}mvs_conversation_participants WHERE conversation_id=${conv} AND user_id=${user}`);
        const railOrder = async (pg: Page): Promise<number[]> =>
            (await pg.locator('.bn-dm-rail__list [data-conv-id]').evaluateAll((els) => els.map((e) => Number(e.getAttribute('data-conv-id')))))
                .filter((id) => convs.includes(id));
        const pinnedHeader = (pg: Page) => pg.locator('.bn-dm-rail__list .bn-dm-rail__section').filter({ hasText: 'Pinned' });

        try {
            const withB = await seed(b, `Can you send me the recipe from Sunday? ${stamp}`, 2);
            const withC = await seed(c, `Thanks for lending me the ladder ${stamp}`, 1);

            await loginAs(page, logins.a);
            await ensureOnboarded(page);
            await page.goto(urls.messages, { waitUntil: 'domcontentloaded' });
            await expect(page.locator(`.bn-dm-rail__list [data-conv-id="${withB}"]`)).toBeVisible({ timeout: 10_000 });
            expect(await railOrder(page)).toEqual([withC, withB]);
            await expect(pinnedHeader(page)).toHaveCount(0);

            // Pin the older thread from its info panel.
            await page.goto(`${urls.messages}?conversation=${withB}`, { waitUntil: 'domcontentloaded' });
            await page.getByRole('button', { name: 'Conversation info' }).first().click();
            const pinBtn = page.locator('.bn-dm-info__actions button').filter({ hasText: /Pin conversation|Unpin conversation/ });
            await expect(pinBtn).toBeVisible();
            await expect(pinBtn).toHaveAttribute('aria-pressed', 'false');
            const pinned = page.waitForResponse((r) => /\/conversations\/\d+/.test(r.url()) && r.request().method() === 'PATCH');
            await pinBtn.click();
            expect((await pinned).status()).toBe(200);
            await expect(pinBtn).toHaveAttribute('aria-pressed', 'true');
            await expect(pinBtn).toContainText('Unpin conversation');
            await expect.poll(() => pinFlag(withB, a)).toBe(1);
            expect(await pinFlag(withB, b), 'a pin must not touch the other participant').toBe(0);
            // Where the rail sits beside the thread (wide screens) it re-orders without a reload.
            if (await page.locator('.bn-dm-rail__list').isVisible()) {
                await expect.poll(() => railOrder(page)).toEqual([withB, withC]);
                await expect(pinnedHeader(page)).toBeVisible();
            }

            // Survives a reload: first in the rail under a Pinned header.
            await page.goto(urls.messages, { waitUntil: 'domcontentloaded' });
            await expect(pinnedHeader(page)).toBeVisible({ timeout: 10_000 });
            expect(await railOrder(page)).toEqual([withB, withC]);
            await expect(page.locator(`.bn-dm-rail__list [data-conv-id="${withB}"] .bn-dm-rail__item-pin`)).toHaveCount(1);

            // B's own list is unaffected.
            await loginAs(page, logins.b);
            await ensureOnboarded(page);
            await page.goto(urls.messages, { waitUntil: 'domcontentloaded' });
            await expect(page.locator(`.bn-dm-rail__list [data-conv-id="${withB}"]`)).toBeVisible({ timeout: 10_000 });
            await expect(pinnedHeader(page)).toHaveCount(0);
            await expect(page.locator(`.bn-dm-rail__list [data-conv-id="${withB}"] .bn-dm-rail__item-pin`)).toHaveCount(0);

            // Unpin as A: the newest-first order is back.
            await loginAs(page, logins.a);
            await page.goto(`${urls.messages}?conversation=${withB}`, { waitUntil: 'domcontentloaded' });
            await page.getByRole('button', { name: 'Conversation info' }).first().click();
            await expect(pinBtn).toHaveAttribute('aria-pressed', 'true');
            await pinBtn.click();
            await expect(pinBtn).toHaveAttribute('aria-pressed', 'false');
            await expect.poll(() => pinFlag(withB, a)).toBe(0);
            await page.goto(urls.messages, { waitUntil: 'domcontentloaded' });
            await expect(page.locator(`.bn-dm-rail__list [data-conv-id="${withB}"]`)).toBeVisible({ timeout: 10_000 });
            await expect(pinnedHeader(page)).toHaveCount(0);
            expect(await railOrder(page)).toEqual([withC, withB]);
        } finally {
            await deleteConversations(convs);
            await dbScalar(`DELETE FROM ${p}bn_notifications WHERE recipient_id IN (${a},${b},${c}) OR sender_id IN (${a},${b},${c})`).catch(() => '');
            await wp(['user', 'delete', String(a), String(b), String(c), '--yes']).catch(() => '');
        }
    });
});
