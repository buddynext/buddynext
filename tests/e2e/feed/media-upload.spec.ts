import { test, expect } from '../_fixtures/auth.fixture';
import { softSkip } from '../_fixtures/precondition';
import { loginAs } from '../_fixtures/actor';
import { sel, urls } from '../_fixtures/selectors';
import { readRestNonce, postIdOfCard, deletePostRest, restGet } from '../_fixtures/feed-wave1.helpers';
import { solidPng } from '../_fixtures/solid-png';
import type { Page } from '@playwright/test';

type MediaPost = { media_ids?: number[] | null; media?: Array<{ id: number; type?: string; url?: string }> };

/**
 * EFFECT: the stored post carries exactly the uploaded media id, and the post route resolves
 * it to an image with a URL a client can load. A tile on the card proves the render only.
 */
async function expectStoredMedia(page: Page, nonce: string, postId: number, mediaId: number): Promise<void> {
    expect(postId, 'resolved server post id').toBeGreaterThan(0);
    const stored = await restGet<MediaPost>(page.request, nonce, `/posts/${postId}`);
    expect(stored.status, 'GET /posts/{id}').toBe(200);
    expect((stored.body.media_ids ?? []).map(Number), 'stored media_ids').toEqual([mediaId]);
    const media = stored.body.media ?? [];
    expect(media.map((m) => Number(m.id)), 'media resolved by the route').toEqual([mediaId]);
    expect(media[0].type, 'resolved media type').toBe('image');
    expect(media[0].url, 'resolved media url').toBeTruthy();
}

const MEMBER_LOGIN = process.env.BN_TEST_OTHER_USER ?? 'alice';

/**
 * J-503 media upload in the composer (B1).
 *
 * Written from the member's promise: "the photo I attach is on the post — it is
 * a photo card, not a line of text." The coverage matrix had media upload
 * MISSING. This attaches a real image through the composer's file picker, waits
 * for the WPMediaVerse upload to land (the tile gains a data-media-id), posts,
 * and after a full reload asserts the card carries a rendered media tile — the
 * server actually stored and re-served the attachment. A composer that flips a
 * preview but drops the media on submit fails here.
 *
 * Media routes through WPMediaVerse; the Image tool is server-gated on the
 * engine being active. If the button is absent the engine is genuinely off, so
 * we softSkip with a clear reason rather than a false pass.
 *
 * Covers: cap-post-text-links-images-video-and-polls
 * Roles: admin, member
 */
test.describe('feed / media upload', () => {
    const pickMedia = '.bn-composer__tools .bn-composer__tool[data-wp-on--click="actions.pickMedia"]';
    const mediaThumbReady = '.bn-composer__media-thumb[data-media-id]';
    const cardMedia = '.bn-post-card__media, .bn-media-tile__img';

    // A small, genuinely valid PNG (10x10, solid). The hand-typed base64 this replaced had a bad IDAT
    // checksum, which the media engine now rejects as an unreadable image.
    const pngBuffer = solidPng(10, 10).buffer;

    test('J-503 an attached image renders as media on the resulting post', async ({ authenticatedPage: page }, testInfo) => {
        let createdId = 0;
        let nonce = '';
        const stamp = Date.now().toString().slice(-6);
        const caption = `Fresh snow on the mountain this morning ${stamp}`;

        try {
            await page.goto(urls.feed);
            await expect(page.locator(sel.composer).first()).toBeVisible();
            nonce = await readRestNonce(page);

            const picker = page.locator(pickMedia).first();
            if (!(await picker.isVisible().catch(() => false))) {
                softSkip(testInfo, 'Image tool absent — WPMediaVerse media engine is not active on this site.');
                return;
            }

            await page.locator(sel.composerTextarea).first().fill(caption);

            // pickMedia wires the file-input change listener then opens the chooser.
            const [chooser] = await Promise.all([
                page.waitForEvent('filechooser'),
                picker.click(),
            ]);
            await chooser.setFiles({ name: `j503-${stamp}.png`, mimeType: 'image/png', buffer: pngBuffer });

            // Upload landed when the tile carries a real media id (is-uploading cleared).
            await expect(page.locator(mediaThumbReady).first()).toBeVisible({ timeout: 20_000 });
            const mediaId = Number(await page.locator(mediaThumbReady).first().getAttribute('data-media-id'));
            expect(mediaId, 'uploaded media id on the composer tile').toBeGreaterThan(0);

            await page.locator(sel.composerSubmit).first().click();
            await expect(page.locator(sel.postCard).filter({ hasText: caption }).first()).toBeVisible({ timeout: 10_000 });

            // Reload; the persisted card must present the media, not text alone.
            await page.goto(urls.feed);
            const card = page.locator(sel.postCard).filter({ hasText: caption }).first();
            await expect(card).toBeVisible({ timeout: 10_000 });
            createdId = await postIdOfCard(page, caption);
            await expect(card.locator(cardMedia).first()).toBeVisible({ timeout: 10_000 });
            // And a real <img> tile, not just an empty media wrapper.
            await expect(card.locator('.bn-media-tile__img, .bn-post-card__media img').first()).toBeVisible();
            await expectStoredMedia(page, nonce, createdId, mediaId);
        } finally {
            await deletePostRest(page.request, nonce, createdId).catch(() => {});
        }
    });

    /**
     * J-503 member leg. Same effect bar as the admin walk, from an ordinary
     * subscriber's composer: the attached image is on the resulting post — a
     * real media tile, not a line of text — after a full reload.
     */
    test('J-503 member  -  a member-attached image renders as media on the resulting post', async ({ page }, testInfo) => {
        await loginAs(page, MEMBER_LOGIN);
        let createdId = 0;
        let nonce = '';
        const stamp = Date.now().toString().slice(-6);
        const caption = `Our tomato harvest is finally coming in ${stamp}`;

        try {
            await page.goto(urls.feed);
            await expect(page.locator(sel.composer).first()).toBeVisible();
            nonce = await readRestNonce(page);

            const picker = page.locator(pickMedia).first();
            if (!(await picker.isVisible().catch(() => false))) {
                softSkip(testInfo, 'Image tool absent — WPMediaVerse media engine is not active on this site.');
                return;
            }

            await page.locator(sel.composerTextarea).first().fill(caption);

            const [chooser] = await Promise.all([
                page.waitForEvent('filechooser'),
                picker.click(),
            ]);
            await chooser.setFiles({ name: `j503m-${stamp}.png`, mimeType: 'image/png', buffer: pngBuffer });

            await expect(page.locator(mediaThumbReady).first()).toBeVisible({ timeout: 20_000 });
            const mediaId = Number(await page.locator(mediaThumbReady).first().getAttribute('data-media-id'));
            expect(mediaId, 'uploaded media id on the composer tile').toBeGreaterThan(0);

            await page.locator(sel.composerSubmit).first().click();
            await expect(page.locator(sel.postCard).filter({ hasText: caption }).first()).toBeVisible({ timeout: 10_000 });

            await page.goto(urls.feed);
            const card = page.locator(sel.postCard).filter({ hasText: caption }).first();
            await expect(card).toBeVisible({ timeout: 10_000 });
            createdId = await postIdOfCard(page, caption);
            await expect(card.locator(cardMedia).first()).toBeVisible({ timeout: 10_000 });
            await expect(card.locator('.bn-media-tile__img, .bn-post-card__media img').first()).toBeVisible();
            await expectStoredMedia(page, nonce, createdId, mediaId);
        } finally {
            await deletePostRest(page.request, nonce, createdId).catch(() => {});
        }
    });
});
