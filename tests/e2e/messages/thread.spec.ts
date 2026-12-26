import { test, expect } from '../_fixtures/auth.fixture';
import { sel, urls } from '../_fixtures/selectors';
import { dbCount, dbScalar, tablePrefix, userId, wp } from '../_fixtures/wp';
import { idsOf, restJson } from '../_fixtures/effects';
import { bnNonce } from '../_fixtures/spaces-rest';
import { softSkip } from '../_fixtures/precondition';

/**
 * J-46 new thread + J-47 request accept, through the WPMediaVerse bridge.
 *
 * Covers: cap-integrate-with-wbcom-plugins
 * Roles: member
 *
 * Skips with the reason on a site without direct messaging.
 */
test.describe('messages / thread', () => {
    // Runs wherever direct messaging is available (WPMediaVerse active), the
    // same check the Messages hub uses; skips with the reason elsewhere.
    test.beforeAll(async () => {
        const on = (await wp(['eval', "echo \\BuddyNext\\Messages\\MessagesData::available() ? '1' : '0';"]).catch(() => '0')).trim();
        test.skip('1' !== on, 'J-46 / J-47 need direct messaging (WPMediaVerse) active on this site.');
    });

    test('thread surface accepts a message send', async ({ authenticatedPage: page }, testInfo) => {
        const me = await userId(process.env.BN_TEST_USER ?? 'varundubey');
        const other = await userId(process.env.BN_TEST_OTHER_USER ?? 'alice');
        expect(me, 'test member must exist').toBeGreaterThan(0);
        expect(other, 'recipient member must exist').toBeGreaterThan(0);
        const p = await tablePrefix();
        const text = `Hey, are we still on for the farmers market on Saturday ${Date.now().toString().slice(-8)}`;
        const mine = `FROM ${p}mvs_messages WHERE sender_id = ${me} AND content LIKE '%${text}%'`;

        try {
            // `?to=` opens the existing thread with that member, or a compose-pending pane whose
            // first send creates it (messages/native.php:100-122).
            await page.goto(`${urls.messages}?to=${other}`, { waitUntil: 'domcontentloaded' });
            const thread = page.locator(sel.dmThread).first();
            await expect(thread).toBeVisible();

            // The composer field is `.bn-dm-composer__input` (parts/dm-composer.php:138); the
            // shared `.bn-dm-input textarea` matches nothing.
            const input = page.locator('.bn-dm-composer__input').first();
            if (!(await input.isVisible().catch(() => false))) {
                softSkip(testInfo, 'No composer for this recipient (DM access level or a block refuses the pair).');
                return;
            }
            // "<" and "&" must arrive and show as typed: the messages route reads HTML.
            await input.fill(`${text} if a<b & c`);
            await input.press('Enter');
            await expect(thread).toContainText(`${text} if a<b & c`, { timeout: 10_000 });
            // Drawn live, not on reload: exactly one "Today" line.
            await expect(thread.locator('.bn-dm-divider', { hasText: 'Today' })).toHaveCount(1);

            // EFFECT: exactly one row for THIS message from THIS sender (the thread could echo the
            // text optimistically; a time-window count would pass on anybody's message).
            await expect.poll(() => dbCount(`SELECT COUNT(*) ${mine}`), { timeout: 10_000 }).toBe(1);
            const convId = Number(await dbScalar(`SELECT conversation_id ${mine} LIMIT 1`));
            expect(convId, 'message row carries no conversation').toBeGreaterThan(0);

            // EFFECT: the conversation route serves it back, and the inbox route lists the thread.
            const msgs = await restJson(page, `/wp-json/mvs/v1/conversations/${convId}/messages`);
            expect(msgs.status, `GET conversations/${convId}/messages`).toBe(200);
            expect(JSON.stringify(msgs.data), 'sent message missing from the conversation route').toContain(text);
            const inbox = await restJson(page, '/wp-json/mvs/v1/me/conversations?per_page=50');
            expect(inbox.status, 'GET me/conversations').toBe(200);
            if (idsOf(inbox.data).length < 50) {
                expect(idsOf(inbox.data), 'thread missing from the sender inbox route').toContain(convId);
            }

            // EFFECT: it survives a reload as a server-rendered bubble in that thread.
            await page.goto(`${urls.messages}?conversation=${convId}`, { waitUntil: 'domcontentloaded' });
            await expect(page.locator(sel.dmThread).first()).toContainText(text, { timeout: 10_000 });
        } finally {
            // Remove only the message this run sent.
            const id = Number(await dbScalar(`SELECT id ${mine} LIMIT 1`).catch(() => '0'));
            if (id > 0) {
                const nonce = await bnNonce(page);
                await page.request
                    .delete(`/wp-json/mvs/v1/messages/${id}`, { headers: { 'X-WP-Nonce': nonce } })
                    .catch(() => undefined);
            }
        }
    });
});
