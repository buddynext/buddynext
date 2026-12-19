import { test, expect } from '../_fixtures/auth.fixture';
import { urls } from '../_fixtures/selectors';
import { bnApi, bnNonce } from '../_fixtures/spaces-rest';
import { solidPng } from '../_fixtures/solid-png';
import { drainQueue, wp } from '../_fixtures/wp';

/**
 * J-878-search-empty-tab-and-result-links.
 *
 * Covers: cap-search-members-spaces-and-posts
 * Roles: admin
 *
 * Community search, as a member uses it:
 * - a post result and a media result are links: the whole card opens the post or the
 *   media item (the address it goes to is the one the post / media route reports);
 * - a tab with no matches says so ONCE, tells the member other tabs have matches and
 *   links to all results, which then lists the post;
 * - a query with no matches anywhere says so once and suggests checking the spelling,
 *   with no See all results link.
 *
 * Seeds one post and one MediaVerse library photo with a word only this run uses;
 * both are deleted in `finally`.
 */
const SEARCH = '/activity/search/';

test.describe('search / empty tab and result links (J-878)', () => {
    test.setTimeout(150_000);

    test('J-878 post and media results open their item; an empty tab says so once', async ({ authenticatedPage: page }) => {
        const stamp = Date.now().toString().slice(-6);
        const word = `zephyrkite${stamp}`;
        let postId = 0;
        let mediaId = 0;
        try {
            await page.goto(urls.feed, { waitUntil: 'domcontentloaded' });
            const created = await bnApi(page, 'POST', '/posts', { type: 'text', content: `Flying the ${word} over the dunes this weekend if the wind holds` });
            expect(created.status, `seed post failed: ${JSON.stringify(created.data)}`).toBe(201);
            postId = Number((created.data as { id?: number }).id);

            // A photo uploaded to the library and never shared in a post, found by its title.
            const png = solidPng(64, 48);
            const nonce = await bnNonce(page);
            const upload = await page.evaluate(
                async ({ b64, name, title, nonce }) => {
                    const bin = atob(b64);
                    const bytes = new Uint8Array(bin.length);
                    for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
                    const fd = new FormData();
                    fd.append('file', new Blob([bytes], { type: 'image/png' }), name);
                    fd.append('privacy', 'public');
                    fd.append('title', title);
                    const r = await fetch('/wp-json/buddynext/v1/me/media', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': nonce }, body: fd });
                    return { status: r.status, data: await r.json().catch(() => null) };
                },
                { b64: png.buffer.toString('base64'), name: `kite-${stamp}.png`, title: `${word} kite at sunset`, nonce }
            );
            test.skip(upload.status === 404, 'J-878 media leg needs the MediaVerse media engine.');
            expect(upload.status, `media upload failed: ${JSON.stringify(upload.data)}`).toBeLessThan(300);
            mediaId = Number((upload.data as { media?: { id?: number } })?.media?.id ?? 0);
            expect(mediaId).toBeGreaterThan(0);
            await drainQueue(['buddynext_async_index_post', 'buddynext_async_index_hashtags']);

            // The post's own address (the one every other surface links to) is where the card must go.
            const postUrl = (await wp(['eval', `echo \\BuddyNext\\Core\\PageRouter::post_url( ${postId} );`])).trim();

            // Posts tab: the whole card opens the post.
            await page.goto(`${SEARCH}?q=${word}&type=posts`, { waitUntil: 'domcontentloaded' });
            const postCard = page.locator('.bn-search-row--post').filter({ hasText: word }).first();
            await expect(postCard).toBeVisible({ timeout: 10_000 });
            const postLink = postCard.locator('a.bn-search-row__open');
            const postHref = (await postLink.getAttribute('href')) ?? '';
            expect(new URL(postHref, page.url()).pathname).toBe(new URL(postUrl).pathname);
            await postLink.click();
            await expect(page).toHaveURL(new URL(postHref, page.url()).href);
            await expect(page.getByText(`Flying the ${word} over the dunes`).first()).toBeVisible();

            // Media tab: the library photo is a link that opens the item.
            await page.goto(`${SEARCH}?q=${word}&type=media`, { waitUntil: 'domcontentloaded' });
            const mediaCard = page.locator('.bn-search-row').filter({ hasText: `${word} kite at sunset` }).first();
            await expect(mediaCard).toBeVisible({ timeout: 10_000 });
            const mediaLink = mediaCard.locator('a.bn-search-row__open');
            const mediaHref = (await mediaLink.getAttribute('href')) ?? '';
            expect(mediaHref, 'a media result must link somewhere').not.toBe('');
            // The item's address hands over to its owner's Media tab, which opens that item.
            await mediaLink.click();
            await expect(page).toHaveURL(new RegExp(`[?&]bn_media=${mediaId}\\b`), { timeout: 15_000 });
            await expect(page.locator('.bn-lightbox').first()).toBeVisible({ timeout: 10_000 });
            await expect(page.locator('.bn-lightbox .bn-lightbox__media').first()).toBeVisible();

            // Members tab: nothing there, said once, with a way to the other matches.
            await page.goto(`${SEARCH}?q=${word}&type=members`, { waitUntil: 'domcontentloaded' });
            const empty = page.locator('.bn-search-empty');
            await expect(empty).toHaveCount(1);
            await expect(empty).toContainText(`Nothing found for "${word}"`);
            await expect(page.getByText(`Nothing found for "${word}"`)).toHaveCount(1);
            await expect(empty).toContainText('Nothing in this tab, but other tabs have matches.');
            await empty.getByRole('link', { name: 'See all results' }).click();
            await expect(page.locator('.bn-search-row--post').filter({ hasText: word }).first()).toBeVisible({ timeout: 10_000 });
            await expect(page.locator('.bn-search-empty')).toHaveCount(0);

            // Nothing anywhere: one message, a spelling hint, nowhere else to send them.
            const none = `qqxv${stamp}nomatch`;
            await page.goto(`${SEARCH}?q=${none}`, { waitUntil: 'domcontentloaded' });
            await expect(page.locator('.bn-search-empty')).toHaveCount(1);
            await expect(page.getByText(`Nothing found for "${none}"`)).toHaveCount(1);
            await expect(page.locator('.bn-search-empty')).toContainText('Check the spelling, or try a different or shorter word.');
            await expect(page.getByRole('link', { name: 'See all results' })).toHaveCount(0);
        } finally {
            if (postId > 0) {
                await bnApi(page, 'DELETE', `/posts/${postId}`).catch(() => undefined);
            }
            if (mediaId > 0) {
                await bnApi(page, 'DELETE', `/me/media/${mediaId}`).catch(() => undefined);
            }
        }
    });
});
