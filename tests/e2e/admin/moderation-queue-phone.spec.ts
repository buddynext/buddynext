import { test, expect } from '../_fixtures/auth.fixture';
import { reachable } from '../_fixtures/css';
import { dbExec, dbScalar, ensureUser, tablePrefix, userId, wp } from '../_fixtures/wp';

/**
 * J-880-moderation-queue-on-a-phone.
 *
 * Covers: cap-review-a-queue-of-reports-in-wp-admin, cap-work-on-a-phone
 * Roles: admin
 *
 * At 390px the five-column moderation tables were clipped by their card, cutting Dismiss,
 * Remove content and More in half. Every queue table must scroll sideways inside its own card.
 */
const AUTHOR = 'bn_e2e_mq_author';
const REPORTER = 'bn_e2e_mq_reporter';
const HELD = 'bn_e2e_mq_held';
const tab = (name: string): string => `/wp-admin/admin.php?page=buddynext-moderation&tab=${name}`;

test.describe('moderation / queue on a phone', () => {
    let postId = 0;
    let pendingId = 0;
    let reportId = 0;
    let ids: number[] = [];

    test.use({ viewport: { width: 390, height: 844 } });

    test.beforeAll(async () => {
        const author = await ensureUser(AUTHOR, `${AUTHOR}@example.com`, 'Marta Kowalska');
        const reporter = await ensureUser(REPORTER, `${REPORTER}@example.com`, 'Jonas Weber');
        const held = await ensureUser(HELD, `${HELD}@example.com`, 'Ines Duarte');
        ids = [author, reporter, held];
        const out = await wp([
            'eval',
            `$p = new \\BuddyNext\\Feed\\PostService(); $m = new \\BuddyNext\\Moderation\\ModerationService();` +
                ` $a = $p->create( ${author}, array( 'type' => 'text', 'content' => 'Limited time offer on refurbished phones this weekend', 'privacy' => 'public' ) );` +
                ` $b = $p->create( ${author}, array( 'type' => 'text', 'content' => 'First post from a new neighbour, saying hello', 'privacy' => 'public' ) );` +
                ` global $wpdb; $wpdb->update( $wpdb->prefix . 'bn_posts', array( 'status' => 'pending' ), array( 'id' => $b ) );` +
                ` $r = $m->report( ${reporter}, 'post', $a, 'spam' ); $s = $m->suspend_user( ${held}, 1, 'Repeated spam links' );` +
                ` $ap = $m->create_appeal( ${held}, 'I did not know those links were not allowed, sorry.' );` +
                ` echo 'SEED:' . implode( ',', array_map( fn( $x ) => is_wp_error( $x ) ? $x->get_error_code() : (int) $x, array( $a, $b, $r, $s, $ap ) ) );`,
        ]);
        const m = out.match(/SEED:(\d+),(\d+),(\d+),(\d+),(\d+)/);
        expect(m, `seed failed: ${out.slice(-200)}`).not.toBeNull();
        [postId, pendingId, reportId] = [Number(m![1]), Number(m![2]), Number(m![3])];
    });

    test.afterAll(async () => {
        const p = await tablePrefix();
        if (ids.length === 3) {
            await dbExec(
                `DELETE FROM ${p}bn_appeals WHERE user_id = ${ids[2]}; DELETE FROM ${p}bn_user_suspensions WHERE user_id = ${ids[2]};` +
                    ` DELETE FROM ${p}bn_reports WHERE reporter_id = ${ids[1]} OR object_id IN (${postId || 0}, ${pendingId || 0}) AND object_type = 'post'`
            );
        }
        for (const id of [postId, pendingId].filter(Boolean)) {
            await wp(['eval', `( new \\BuddyNext\\Feed\\PostService() )->delete( ${id}, 1 );`]).catch(() => undefined);
        }
        for (const login of [AUTHOR, REPORTER, HELD]) {
            const id = await userId(login);
            if (id > 0) await wp(['user', 'delete', String(id), '--yes']).catch(() => undefined);
        }
    });

    for (const name of ['reports', 'pending', 'suspensions', 'appeals', 'log']) {
        test(`J-880 the ${name} table keeps every column and action within reach at 390px`, async ({ authenticatedPage: page }) => {
            await page.goto(tab(name), { waitUntil: 'domcontentloaded' });
            const table = page.locator('.bn-settings-section table.widefat').first();
            await expect(table, `${name}: the seeded row gives this tab a table`).toBeVisible();

            const box = await table.evaluate((t) => {
                // The nearest ancestor that clips or scrolls decides whether the far columns can be reached.
                let holder: HTMLElement | null = t.parentElement;
                while (holder && getComputedStyle(holder).overflowX === 'visible') holder = holder.parentElement;
                const card = t.closest('.bn-settings-section')!.getBoundingClientRect();
                const h = holder!.getBoundingClientRect();
                return {
                    mode: getComputedStyle(holder!).overflowX,
                    inCard: h.left >= card.left - 1 && h.right <= card.right + 1 && !!t.closest('.bn-settings-section')!.contains(holder),
                    tableWider: t.getBoundingClientRect().width > holder!.clientWidth + 1,
                    canScroll: holder!.scrollWidth > holder!.clientWidth,
                    pageOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                };
            });
            expect(box.inCard, `${name}: the scroller sits inside the card`).toBe(true);
            expect(['auto', 'scroll'], `${name}: overflow-x of what holds the table`).toContain(box.mode);
            expect(box.canScroll, `${name}: a table wider than its card can be scrolled`).toBe(box.tableWider);
            expect(box.pageOverflow, `${name}: the page itself does not scroll sideways`).toBeLessThanOrEqual(1);

            // Every control in the first row can be brought into view and tapped whole.
            const controls = table.locator('tbody tr').first().locator('button:visible, a.bn-btn:visible');
            for (let i = 0; i < (await controls.count()); i++) {
                const c = controls.nth(i);
                await c.scrollIntoViewIfNeeded();
                expect(await reachable(c), `${name}: "${(await c.innerText()) || (await c.getAttribute('aria-label'))}" is cut off`).toBe(true);
            }
        });
    }

    test('J-880 Dismiss, Remove content and More all work from the phone', async ({ authenticatedPage: page }) => {
        await page.goto(tab('reports'), { waitUntil: 'domcontentloaded' });
        const row = page.locator('.bn-mod-queue tbody tr').filter({ has: page.locator(`input[name="report_id"][value="${reportId}"]`) });
        for (const name of ['Dismiss', 'Remove content']) {
            const b = row.locator('.bn-row-actions > form button, .bn-row-actions > button').filter({ hasText: name }).first();
            await b.scrollIntoViewIfNeeded();
            expect(await reachable(b), `${name} is reachable`).toBe(true);
        }
        const more = row.locator('.bn-more-btn');
        await more.scrollIntoViewIfNeeded();
        expect(await reachable(more), 'More is reachable').toBe(true);
        await more.click();
        const menu = page.locator('.bn-more-dropdown.is-open, .bn-more-menu.open .bn-more-dropdown').first();
        await expect(menu).toBeVisible();
        const m = (await menu.boundingBox())!;
        expect(m.x, 'the menu opens on screen').toBeGreaterThanOrEqual(0);
        expect(m.x + m.width).toBeLessThanOrEqual(391);
        await page.keyboard.press('Escape');

        await row.locator('form:has(input[name="op"][value="dismiss"]) button[type="submit"]').first().click();
        const p = await tablePrefix();
        await expect.poll(() => dbScalar(`SELECT status FROM ${p}bn_reports WHERE id = ${reportId}`)).toBe('dismissed');
    });
});
