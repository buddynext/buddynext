import { test, expect } from '../_fixtures/auth.fixture';
import type { Page } from '@playwright/test';

/**
 * J-832 the member directory lists one order per sort on every surface.
 *
 * Roles: member, guest
 *
 * For each sort, the server-rendered page 1 and page 2 list the same members in the
 * same order as the REST cursor pages, the dropdown shows the sort in use, picking a
 * sort writes ?sort= (none for the default), and old ?orderby= words land on the sort
 * they mean. A guest is not offered the activity sort, and a ?sort=online link gives
 * them the default order. The hidden-presence ordering is covered by
 * tests/Profile/DirectorySortContractTest.php (it needs a non-staff viewer).
 */

async function pageIds(page: Page, url: string): Promise<{ ids: number[]; selected: string }> {
    return page.evaluate(async (u) => {
        const html = await (await fetch(u, { credentials: 'same-origin' })).text();
        const doc = new DOMParser().parseFromString(html, 'text/html');
        return {
            ids: [...doc.querySelectorAll('.bn-md-grid [data-user-id]')].map((e) => Number((e as HTMLElement).dataset.userId)),
            selected: (doc.querySelector('.bn-md-strip__sort') as HTMLSelectElement | null)?.value ?? '',
        };
    }, url);
}

async function restIds(page: Page, sort: string, perPage: number): Promise<number[]> {
    return page.evaluate(async ({ s, n }) => {
        const ctx = JSON.parse(document.querySelector('.bn-member-directory')!.getAttribute('data-wp-context')!);
        const get = async (cursor: string | null) => {
            const q = `/wp-json/buddynext/v1/members?per_page=${n}&sort=${s}${cursor ? `&cursor=${encodeURIComponent(cursor)}` : ''}`;
            return (await fetch(q, { headers: { 'X-WP-Nonce': ctx.restNonce }, credentials: 'same-origin' })).json();
        };
        const first = await get(null);
        const second = first.next_cursor ? await get(first.next_cursor) : { items: [] };
        return [...first.items, ...second.items].map((i: { id?: number; user_id?: number }) => Number(i.id ?? i.user_id));
    }, { s: sort, n: perPage });
}

test('J-832 page, reload, page 2 and REST agree for every sort', async ({ authenticatedPage: page }, info) => {
    test.skip(info.project.name !== 'desktop', 'Order is viewport-independent; desktop only.');
    await page.goto('/members/', { waitUntil: 'domcontentloaded' });

    for (const sort of ['newest', 'alphabetical', 'online']) {
        const p1 = await pageIds(page, `/members/?sort=${sort}`);
        const p2 = await pageIds(page, `/members/page/2/?sort=${sort}`);
        test.skip(p2.ids.length === 0, 'Needs two directory pages of members.');
        const rest = await restIds(page, sort, p1.ids.length);
        expect(p1.selected, `${sort}: dropdown`).toBe(sort);
        expect(p1.ids, `${sort}: page 1`).toEqual(rest.slice(0, p1.ids.length));
        expect(p2.ids, `${sort}: page 2`).toEqual(rest.slice(p1.ids.length, p1.ids.length + p2.ids.length));
    }

    const legacy = await pageIds(page, '/members/?orderby=post_count');
    expect(legacy.selected).toBe('online');
    expect(legacy.ids).toEqual((await pageIds(page, '/members/?sort=online')).ids);
    expect((await pageIds(page, '/members/?orderby=display_name')).selected).toBe('alphabetical');
});

test('J-832 the dropdown writes ?sort= and the live order matches the page', async ({ authenticatedPage: page }) => {
    await page.goto('/members/', { waitUntil: 'domcontentloaded' });
    const select = page.locator('.bn-md-strip__sort').first();
    await select.selectOption('alphabetical');
    await expect(page).toHaveURL(/[?&]sort=alphabetical/);
    const expected = (await pageIds(page, '/members/?sort=alphabetical')).ids.slice(0, 3);
    await expect.poll(async () => page.locator('.bn-md-grid [data-user-id]').evaluateAll((els) => els.slice(0, 3).map((e) => Number((e as HTMLElement).dataset.userId)))).toEqual(expected);

    await select.selectOption('newest');
    await expect(page).not.toHaveURL(/[?&]sort=/);
});

test('J-832 a guest gets no activity sort and the default order for it', async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    await page.goto('/members/?sort=online', { waitUntil: 'domcontentloaded' });
    const options = await page.locator('.bn-md-strip__sort option').evaluateAll((els) => els.map((e) => (e as HTMLOptionElement).value));
    expect(options).not.toContain('online');
    await expect(page.locator('.bn-md-strip__online-input')).toHaveCount(0);
    const online = await pageIds(page, '/members/?sort=online');
    expect(online.selected).toBe('newest');
    expect(online.ids).toEqual((await pageIds(page, '/members/')).ids);
    await context.close();
});
