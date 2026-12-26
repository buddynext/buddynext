import { test, expect } from '../_fixtures/auth.fixture';
import { softSkip } from '../_fixtures/precondition';
import { sel, urls } from '../_fixtures/selectors';
import { readRestNonce, postIdOfCard, deletePostRest, restGet } from '../_fixtures/feed-wave1.helpers';
import { dbScalar, tablePrefix } from '../_fixtures/wp';
import type { Page } from '@playwright/test';

/**
 * J-560..J-563 media lightbox (B5), J-888-lightbox-delete-goes-to-trash,
 * J-1000-lightbox-specific-people, J-1001-lightbox-caption.
 *
 * Written from the member's promise: "I tap a photo in the feed and it opens
 * full-size; I can page between the photos on a post; and my reaction / favorite
 * / comment on it actually stick. A logged-out visitor can look and download but
 * cannot touch any of that." The coverage matrix had every B5 lightbox row
 * MISSING. The lightbox is BN-owned UX (assets/js/media/lightbox.js) driving the
 * WPMediaVerse engine routes (mvs/v1/media/{id}/...); it opens from feed media
 * tiles (`.bn-media-tile[data-bn-media-id]`) into the footer shell
 * (`.bn-lightbox`, templates/partials/media-lightbox.php).
 *
 * Effect discipline: open is proven by the media element actually mounting on the
 * stage; prev/next by the stage media CHANGING; the write actions by CLOSING and
 * RE-OPENING the lightbox — which re-fetches state from the engine (loadPanel) —
 * so a react/favorite/comment is asserted as SERVER truth, not an optimistic
 * flip; and the guest gate by the write controls being ABSENT from the DOM for a
 * logged-out visitor while view + download remain. Every seeded post is deleted
 * in `finally`. Media routes through WPMediaVerse; when the Image tool is absent
 * the engine is off and the spec soft-skips on that real precondition.
 *
 * Covers: cap-bookmark-and-reshare-posts, cap-let-members-react-comment-and-reply
 * Roles: admin, anon
 */
test.describe('feed / media lightbox', () => {
    // Per-spec selectors (shared selectors.ts is off-limits for parallel agents).
    const pickMedia = '.bn-composer__tools .bn-composer__tool[data-wp-on--click="actions.pickMedia"]';
    const mediaThumbReady = '.bn-composer__media-thumb[data-media-id]';
    // Relative tile selector — composed against a post card via card.locator(),
    // and against the page for the guest permalink. Do NOT prefix with
    // .bn-post-card or card.locator() would look for a nested post card.
    const mediaTile = '.bn-media-tile[data-bn-media-id][data-media-type="image"]';
    const lightbox = '.bn-lightbox';
    const lbMedia = '.bn-lightbox .bn-lightbox__media';
    const lbNext = '.bn-lightbox [data-bn-lb-next]';
    const lbPrev = '.bn-lightbox [data-bn-lb-prev]';
    const lbClose = '.bn-lightbox .bn-lightbox__close[data-bn-lb-close]';
    const lbReaction = '.bn-lightbox .bn-lightbox__reaction';
    const lbFavorite = '.bn-lightbox [data-bn-lb-favorite]';
    const lbSave = '.bn-lightbox [data-bn-lb-save]';
    const lbCommentInput = '.bn-lightbox [data-bn-lb-comment-input]';
    const lbCommentForm = '.bn-lightbox [data-bn-lb-comment-form]';
    const lbComments = '.bn-lightbox [data-bn-lb-comments]';
    const lbDownload = '.bn-lightbox [data-bn-lb-download]';
    // Relative — composed under lbComments via .locator(); no .bn-lightbox prefix.
    const lbComment = '.bn-lightbox__comment';

    // Two distinct 10x10 PNGs (red / blue) so a 2-item post has visibly different
    // stage sources — prev/next must change the media, not just the index.
    const redPng = Buffer.from(
        'iVBORw0KGgoAAAANSUhEUgAAAAoAAAAKCAIAAAACUFjqAAAAEklEQVR4nGO4IyeHBzGMSmNDAIhsbWE7QP0RAAAAAElFTkSuQmCC',
        'base64'
    );
    const bluePng = Buffer.from(
        'iVBORw0KGgoAAAANSUhEUgAAAAoAAAAKCAIAAAACUFjqAAAAEklEQVR4nGOQk7uDBzGMSmNDAPPtbWGFsfM9AAAAAElFTkSuQmCC',
        'base64'
    );

    /**
     * Compose a public post with `files.length` images through the real composer
     * upload flow, publish it, and return its server post id. Returns 0 with a
     * soft-skip signalled by the caller when the media engine is off.
     */
    async function createMediaPost(
        page: Page,
        caption: string,
        files: Array<{ name: string; buffer: Buffer }>
    ): Promise<number> {
        await page.goto(urls.feed);
        await expect(page.locator(sel.composer).first()).toBeVisible();

        const picker = page.locator(pickMedia).first();
        if (!(await picker.isVisible().catch(() => false))) {
            return -1; // engine off — caller soft-skips.
        }

        await page.locator(sel.composerTextarea).first().fill(caption);
        const [chooser] = await Promise.all([
            page.waitForEvent('filechooser'),
            picker.click(),
        ]);
        await chooser.setFiles(files.map((f) => ({ name: f.name, mimeType: 'image/png', buffer: f.buffer })));

        // Each upload lands when its tile carries a real media id.
        await expect(page.locator(mediaThumbReady)).toHaveCount(files.length, { timeout: 30_000 });

        await page.locator(sel.composerSubmit).first().click();
        await expect(page.locator(sel.postCard).filter({ hasText: caption }).first()).toBeVisible({ timeout: 10_000 });

        await page.goto(urls.feed);
        const card = page.locator(sel.postCard).filter({ hasText: caption }).first();
        await expect(card).toBeVisible({ timeout: 10_000 });
        return postIdOfCard(page, caption);
    }

    /** Media ids on the post, per the post route (what any client is served). */
    const storedMediaIds = async (page: Page, nonce: string, postId: number): Promise<number[]> =>
        ((await restGet<{ media?: Array<{ id: number }> }>(page.request, nonce, `/posts/${postId}`)).body.media ?? []).map((m) => Number(m.id));

    /** Media ids on the card's image tiles, in the order they render. */
    const tileMediaIds = async (page: Page, caption: string): Promise<number[]> =>
        page
            .locator(sel.postCard)
            .filter({ hasText: caption })
            .first()
            .locator(mediaTile)
            .evaluateAll((els) => els.map((e) => Number((e as HTMLElement).dataset.bnMediaId)));

    /** GET a WPMediaVerse engine route (mvs/v1), the namespace the lightbox panel reads. */
    const mvsGet = async (page: Page, nonce: string, path: string): Promise<{ status: number; body: unknown }> => {
        const res = await page.request.get(`/wp-json/mvs/v1${path}`, { headers: { 'X-WP-Nonce': nonce } });
        return { status: res.status(), body: await res.json().catch(() => null) };
    };

    const openFirstTile = async (page: Page, caption: string): Promise<void> => {
        const card = page.locator(sel.postCard).filter({ hasText: caption }).first();
        await card.locator(mediaTile).first().scrollIntoViewIfNeeded();
        await card.locator(mediaTile).first().click();
        await expect(page.locator(lightbox)).toBeVisible({ timeout: 8_000 });
        await expect(page.locator(lbMedia).first()).toBeVisible({ timeout: 8_000 });
    };

    test('J-560 tapping a feed photo opens the lightbox with that media', async ({ authenticatedPage: page }, testInfo) => {
        let postId = 0;
        let nonce = '';
        const stamp = Date.now().toString().slice(-6);
        const caption = `Golden hour at Ocean Beach tonight ${stamp}`;

        try {
            await page.goto(urls.feed);
            nonce = await readRestNonce(page);
            postId = await createMediaPost(page, caption, [{ name: `j560-${stamp}.png`, buffer: redPng }]);
            if (postId === -1) {
                softSkip(testInfo, 'Image tool absent — WPMediaVerse media engine is not active.');
                return;
            }
            expect(postId).toBeGreaterThan(0);

            await openFirstTile(page, caption);

            // The stage mounted a real <img> with a src — the media is showing.
            const media = page.locator(lbMedia).first();
            await expect(media).toBeVisible();
            const src = await media.getAttribute('src');
            expect(src, 'lightbox media must have a source').toBeTruthy();

            // EFFECT: the tile that opened is the one media item the post route serves for this post.
            const stored = await storedMediaIds(page, nonce, postId);
            expect(stored.length, 'media items stored on the post').toBe(1);
            expect(await tileMediaIds(page, caption), 'tile media ids vs the post route').toEqual(stored);
        } finally {
            await deletePostRest(page.request, nonce, postId).catch(() => {});
        }
    });

    test('J-561 prev / next pages between the photos on a post', async ({ authenticatedPage: page }, testInfo) => {
        let postId = 0;
        let nonce = '';
        const stamp = Date.now().toString().slice(-6);
        const caption = `Two shots from the ridge walk this morning ${stamp}`;

        try {
            await page.goto(urls.feed);
            nonce = await readRestNonce(page);
            postId = await createMediaPost(page, caption, [
                { name: `j561a-${stamp}.png`, buffer: redPng },
                { name: `j561b-${stamp}.png`, buffer: bluePng },
            ]);
            if (postId === -1) {
                softSkip(testInfo, 'Image tool absent — WPMediaVerse media engine is not active.');
                return;
            }
            expect(postId).toBeGreaterThan(0);

            // Two tiles must have rendered for navigation to be meaningful.
            const card = page.locator(sel.postCard).filter({ hasText: caption }).first();
            const tileCount = await card.locator(mediaTile).count();
            expect(tileCount, 'need 2 image tiles to test prev/next').toBeGreaterThanOrEqual(2);
            // EFFECT: the two tiles being paged are the two media items stored on the post, in order.
            const stored = await storedMediaIds(page, nonce, postId);
            expect(stored.length, 'media items stored on the post').toBe(2);
            expect(await tileMediaIds(page, caption), 'tile media ids vs the post route').toEqual(stored);

            await openFirstTile(page, caption);
            const firstSrc = await page.locator(lbMedia).first().getAttribute('src');

            // Next → the stage media changes.
            await page.locator(lbNext).first().click();
            await expect
                .poll(async () => page.locator(lbMedia).first().getAttribute('src'), { timeout: 8_000 })
                .not.toBe(firstSrc);
            const secondSrc = await page.locator(lbMedia).first().getAttribute('src');
            expect(secondSrc).toBeTruthy();

            // Prev → back to the first media.
            await page.locator(lbPrev).first().click();
            await expect
                .poll(async () => page.locator(lbMedia).first().getAttribute('src'), { timeout: 8_000 })
                .toBe(firstSrc);
        } finally {
            await deletePostRest(page.request, nonce, postId).catch(() => {});
        }
    });

    test('J-562 react / favorite / comment in the lightbox persist across reopen', async ({ authenticatedPage: page }, testInfo) => {
        let postId = 0;
        let nonce = '';
        const stamp = Date.now().toString().slice(-6);
        const caption = `Autumn colors in the old orchard ${stamp}`;
        const commentText = `Love this shot, what lens did you use ${stamp}`;

        try {
            await page.goto(urls.feed);
            nonce = await readRestNonce(page);
            postId = await createMediaPost(page, caption, [{ name: `j562-${stamp}.png`, buffer: redPng }]);
            if (postId === -1) {
                softSkip(testInfo, 'Image tool absent — WPMediaVerse media engine is not active.');
                return;
            }
            expect(postId).toBeGreaterThan(0);

            await openFirstTile(page, caption);

            // The interaction controls exist for a logged-in member.
            const reaction = page.locator(lbReaction).first();
            const save = page.locator(lbSave).first();
            if (!(await reaction.isVisible().catch(() => false))) {
                softSkip(testInfo, 'Lightbox interaction controls absent — reactions may be disabled.');
                return;
            }
            // One Save on a post's photo: the post's own.
            await expect(save).toBeVisible({ timeout: 8_000 });
            await expect(page.locator(lbFavorite).first()).toBeHidden();

            // React (first reaction), save, and comment.
            await reaction.click();
            await expect(reaction).toHaveClass(/is-active/, { timeout: 8_000 });

            await save.click();
            await expect(save).toHaveAttribute('aria-pressed', 'true', { timeout: 8_000 });

            await page.locator(lbCommentInput).first().fill(commentText);
            await page.locator(lbCommentForm).first().evaluate((f) => (f as HTMLFormElement).requestSubmit());
            await expect(page.locator(lbComments).locator(lbComment, { hasText: commentText }).first())
                .toBeVisible({ timeout: 8_000 });

            // Server truth: close and RE-OPEN — loadPanel re-fetches from the engine.
            await page.locator(lbClose).first().click();
            await expect(page.locator(lightbox)).toBeHidden({ timeout: 5_000 });
            await openFirstTile(page, caption);

            await expect(page.locator(lbReaction).first()).toHaveClass(/is-active/, { timeout: 8_000 });
            await expect(page.locator(lbSave).first()).toHaveAttribute('aria-pressed', 'true', { timeout: 8_000 });
            await expect(page.locator(lbComments).locator(lbComment, { hasText: commentText }).first())
                .toBeVisible({ timeout: 8_000 });

            // EFFECT: the three writes, read from the routes themselves rather than the reopened
            // panel. A photo that is a feed post reacts as the POST (lightbox.js reactNow), so
            // the reaction and the save are the post's.
            const rx = await restGet<{ has_reacted?: boolean; count?: number }>(
                page.request,
                nonce,
                `/reactions?object_type=post&object_id=${postId}`
            );
            expect(rx.body.has_reacted, 'my reaction on the post behind the photo').toBe(true);
            expect(rx.body.count, 'reaction count on the post').toBe(1);
            const saved = await restGet<{ viewer_state?: { is_bookmarked?: boolean } }>(page.request, nonce, `/posts/${postId}`);
            expect(saved.body.viewer_state?.is_bookmarked, 'the post is in my saved list').toBe(true);
            // A photo that is a feed post keeps its conversation on the post (the lightbox mirrors it there), so the
            // comment is read from the post thread, the one place the card and the lightbox both show it.
            const thread = await restGet<unknown>(page.request, nonce, `/comments?object_type=post&object_id=${postId}`);
            expect(thread.status, 'GET comments on the post').toBe(200);
            expect(JSON.stringify(thread.body), 'comment stored on the post behind the photo').toContain(commentText);
        } finally {
            await deletePostRest(page.request, nonce, postId).catch(() => {});
        }
    });

    test('J-563 a logged-out visitor gets view + download only (no write controls)', async ({ authenticatedPage: page, browser }, testInfo) => {
        let postId = 0;
        let nonce = '';
        const stamp = Date.now().toString().slice(-6);
        const caption = `Street art found on the way to work ${stamp}`;

        try {
            await page.goto(urls.feed);
            nonce = await readRestNonce(page);
            postId = await createMediaPost(page, caption, [{ name: `j563-${stamp}.png`, buffer: redPng }]);
            if (postId === -1) {
                softSkip(testInfo, 'Image tool absent — WPMediaVerse media engine is not active.');
                return;
            }
            expect(postId).toBeGreaterThan(0);

            // Fresh logged-OUT context on the public permalink.
            const guestCtx = await browser.newContext();
            try {
                const guest = await guestCtx.newPage();
                await guest.goto(`/p/${postId}/`, { waitUntil: 'domcontentloaded' });

                const tile = guest.locator(mediaTile).first();
                if (!(await tile.isVisible().catch(() => false))) {
                    softSkip(testInfo, 'Public permalink does not expose the media tile to guests on this site.');
                    return;
                }
                await tile.click();
                await expect(guest.locator(lightbox)).toBeVisible({ timeout: 8_000 });
                await expect(guest.locator(lbMedia).first()).toBeVisible({ timeout: 8_000 });

                // View + download remain.
                await expect(guest.locator(lbDownload).first()).toBeVisible();

                // Write controls are ABSENT from the DOM (not merely hidden) for a guest.
                await expect(guest.locator(lbReaction)).toHaveCount(0);
                await expect(guest.locator(lbFavorite)).toHaveCount(0);
                await expect(guest.locator(lbCommentForm)).toHaveCount(0);

                // EFFECT: the missing controls are not the only gate. A guest write is refused
                // by the route, and the post still has no reaction.
                const attempt = await guestCtx.request.post('/wp-json/buddynext/v1/reactions/toggle', {
                    data: { object_type: 'post', object_id: postId, emoji: 'like' },
                });
                expect([401, 403], `guest reaction POST -> ${attempt.status()}`).toContain(attempt.status());
                const rx = await restGet<{ count?: number }>(page.request, nonce, `/reactions?object_type=post&object_id=${postId}`);
                expect(rx.body.count, 'reactions on the post after the guest attempt').toBe(0);
            } finally {
                await guestCtx.close().catch(() => {});
            }
        } finally {
            await deletePostRest(page.request, nonce, postId).catch(() => {});
        }
    });

    /**
     * J-888-lightbox-delete-goes-to-trash: deleting your own photo from the viewer is undoable.
     * The engine's own route deletes the file for good, so the viewer must not call it.
     */
    test('J-888 deleting my own photo moves it to the trash, never deletes it for good', async ({ authenticatedPage: page }, testInfo) => {
        let postId = 0;
        let nonce = '';
        let mediaId = 0;
        const stamp = Date.now().toString().slice(-6);
        const caption = `Blurry one from the pier, might take it down ${stamp}`;
        const table = `${await tablePrefix()}mvs_media_index`;
        try {
            await page.goto(urls.feed);
            nonce = await readRestNonce(page);
            postId = await createMediaPost(page, caption, [{ name: `j888-${stamp}.png`, buffer: redPng }]);
            if (postId === -1) {
                softSkip(testInfo, 'Image tool absent: WPMediaVerse media engine is not active.');
                return;
            }
            [mediaId] = await storedMediaIds(page, nonce, postId);
            expect(mediaId).toBeGreaterThan(0);

            const deletes: string[] = [];
            page.on('request', (r) => {
                const method = r.headers()['x-http-method-override'] ?? r.method();
                if (method === 'DELETE') deletes.push(new URL(r.url()).pathname);
            });
            await openFirstTile(page, caption);
            await page.locator('.bn-lightbox [data-bn-lb-more]').click();
            await page.locator('.bn-lightbox [data-bn-lb-delete]').click();
            const confirm = page.locator('.bn-modal__panel').filter({ has: page.getByRole('button', { name: 'Delete', exact: true }) });
            await confirm.getByRole('button', { name: 'Delete', exact: true }).click();

            await expect.poll(() => dbScalar(`SELECT status FROM ${table} WHERE media_id = ${mediaId}`), { message: 'the media row is kept, in the trash' }).toBe('trash');
            expect(deletes, 'the only delete call is BuddyNext\'s trash route').toEqual([`/wp-json/buddynext/v1/me/media/${mediaId}`]);
            await expect(page.locator(`${mediaTile}[data-bn-media-id="${mediaId}"]`), 'and it leaves the page').toHaveCount(0);
        } finally {
            await deletePostRest(page.request, nonce, postId).catch(() => {});
            if (mediaId) {
                await page.request.delete(`/wp-json/mvs/v1/media/${mediaId}?force=true`, { headers: { 'X-WP-Nonce': nonce } }).catch(() => undefined);
            }
        }
    });

    /**
     * J-1000-lightbox-specific-people: the owner says who, and it is saved.
     * Needs MediaVerse Pro 2.8.2, which sends the owner the current list.
     */
    test('J-1000 Specific People asks who, saves the list and shows it again', async ({ authenticatedPage: page }, testInfo) => {
        let postId = 0;
        let nonce = '';
        let mediaId = 0;
        const stamp = Date.now().toString().slice(-6);
        const caption = `Birthday photo, only for a few people ${stamp}`;
        const editPanel = page.locator('.bn-lightbox .bn-lightbox__owner-panel');
        const openEdit = async () => {
            await page.locator('.bn-lightbox [data-bn-lb-more]').click();
            await page.locator('.bn-lightbox [data-bn-lb-edit]').click();
            await expect(editPanel.locator('select')).toBeVisible();
        };
        try {
            await page.goto(urls.feed);
            nonce = await readRestNonce(page);
            postId = await createMediaPost(page, caption, [{ name: `j1000-${stamp}.png`, buffer: redPng }]);
            if (postId === -1) {
                softSkip(testInfo, 'Image tool absent: WPMediaVerse media engine is not active.');
                return;
            }
            [mediaId] = await storedMediaIds(page, nonce, postId);
            const read = async () => (await mvsGet(page, nonce, `/media/${mediaId}`)).body as { privacy: string; custom_users?: Array<{ id: number }> };
            const before = await read();
            if (!before.custom_users) {
                softSkip(testInfo, 'MediaVerse Pro 2.8.2 is not active: Specific People is not offered.');
                return;
            }

            await openFirstTile(page, caption);
            await openEdit();
            await expect(editPanel.getByRole('searchbox')).toBeHidden();
            await editPanel.locator('select').selectOption('custom');
            const save = editPanel.getByRole('button', { name: 'Save changes' });

            await save.click();
            await expect(editPanel.getByRole('searchbox'), 'nobody chosen: it asks instead of saving').toBeFocused();
            expect((await read()).privacy).toBe(before.privacy);

            await editPanel.getByRole('searchbox').fill('ma');
            await editPanel.locator('.bn-lightbox__people-results button').first().click();
            await expect(editPanel.locator('.bn-lightbox__person')).toHaveCount(1);
            await save.click();
            await expect.poll(async () => (await read()).privacy).toBe('custom');
            expect((await read()).custom_users).toHaveLength(1);

            await expect(editPanel.locator('select')).toHaveCount(0);
            await expect(page.locator('.bn-toast'), 'the saved message takes the place of the error').toHaveCount(1);
            await expect(page.locator('.bn-toast')).toContainText(/saved/i);
            await page.locator('.bn-toast .bn-toast__close').click();
            await openEdit();
            await expect(editPanel.locator('.bn-lightbox__person'), 'the list is there when it is opened again').toHaveCount(1);
        } finally {
            await deletePostRest(page.request, nonce, postId).catch(() => {});
            if (mediaId) {
                await page.request.delete(`/wp-json/mvs/v1/media/${mediaId}?force=true`, { headers: { 'X-WP-Nonce': nonce } }).catch(() => undefined);
            }
        }
    });

    /**
     * J-1001-lightbox-caption: a saved title and description show in the viewer at once, and after reopening.
     */
    test('J-1001 the title and description show in the viewer, right after saving and when opened again', async ({ authenticatedPage: page }, testInfo) => {
        let postId = 0;
        let nonce = '';
        let mediaId = 0;
        const stamp = Date.now().toString().slice(-6);
        const caption = `Market day by the river ${stamp}`;
        const shown = page.locator('.bn-lightbox [data-bn-lb-caption]');
        const editPanel = page.locator('.bn-lightbox .bn-lightbox__owner-panel');
        const openEdit = async () => {
            await page.locator('.bn-lightbox [data-bn-lb-more]').click();
            await page.locator('.bn-lightbox [data-bn-lb-edit]').click();
        };
        try {
            await page.goto(urls.feed);
            nonce = await readRestNonce(page);
            postId = await createMediaPost(page, caption, [{ name: `j1001-${stamp}.png`, buffer: redPng }]);
            if (postId === -1) {
                softSkip(testInfo, 'Image tool absent: WPMediaVerse media engine is not active.');
                return;
            }
            [mediaId] = await storedMediaIds(page, nonce, postId);
            await openFirstTile(page, caption);
            await openEdit();
            await editPanel.getByLabel('Title').fill("Tom & Ana's walk");
            await editPanel.getByLabel('Description').fill('Bread & cheese from the stalls.');
            await editPanel.getByRole('button', { name: 'Save changes' }).click();
            await expect(shown.locator('h2')).toHaveText("Tom & Ana's walk");
            await expect(shown.locator('p'), 'an & is an &, not &amp;').toHaveText('Bread & cheese from the stalls.');

            await page.reload();
            await openFirstTile(page, caption);
            await expect(shown.locator('p'), 'still there from the site').toHaveText('Bread & cheese from the stalls.');
            await openEdit();
            await expect(editPanel.getByLabel('Description')).toHaveValue('Bread & cheese from the stalls.');
        } finally {
            await deletePostRest(page.request, nonce, postId).catch(() => {});
            if (mediaId) {
                await page.request.delete(`/wp-json/mvs/v1/media/${mediaId}?force=true`, { headers: { 'X-WP-Nonce': nonce } }).catch(() => undefined);
            }
        }
    });
});
