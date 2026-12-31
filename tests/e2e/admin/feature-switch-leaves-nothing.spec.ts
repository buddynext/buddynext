import { test, expect } from '../_fixtures/auth.fixture';
import type { Page } from '@playwright/test';
import { urls } from '../_fixtures/selectors';
import { bnApi } from '../_fixtures/spaces-rest';
import { restList } from '../_fixtures/effects';
import { dbExec, dbScalar, drainQueue, ensureUser, snapshotOption, tablePrefix, userId, wp } from '../_fixtures/wp';
import { deleteConversations, messagingAvailable, seedDirectConversation } from '../_fixtures/messages';
import { settingsSaved } from '../_fixtures/settings-saved';

/**
 * J-873-announcements-tab-follows-switch + J-874-feature-off-leaves-nothing.
 *
 * Covers: cap-administer-everything-from-one-menu, cap-post-announcements, cap-hashtag-and-follow-topics, cap-let-members-react-comment-and-reply
 * Roles: admin, member
 *
 * The site owner switches features in Settings > Features (real clicks, real save) and
 * every surface of a switched-off feature goes with it, and comes back when it is on.
 *
 * - J-873: with Announcements off the Engagement screen has no Announcements tab, and its
 *   URL does not render the announcements manager; switched on, the tab is back.
 * - J-874: with Hashtags off the feed's Trending Topics card is gone (and the trending
 *   route ranks nothing) though a tag was used this week; with Reactions off a message
 *   in Messages has no React button. Switched back on, both return.
 *
 * buddynext_features is snapshotted first and restored byte for byte in `finally`.
 */
const FEATURES_URL = '/wp-admin/admin.php?page=buddynext-settings&tab=features';
const ENGAGEMENT_URL = '/wp-admin/admin.php?page=buddynext-engagement';

/** Set feature switches on the Features tab and save, as the owner does. */
async function setFeatures(page: Page, want: Record<string, boolean>): Promise<void> {
    await page.goto(FEATURES_URL, { waitUntil: 'domcontentloaded' });
    let changed = false;
    for (const [slug, on] of Object.entries(want)) {
        const toggle = page.locator(`input[type="checkbox"][name="buddynext_features[${slug}]"]`);
        await expect(toggle, `the ${slug} switch is offered`).toBeAttached();
        if ((await toggle.isChecked()) !== on) {
            await toggle.setChecked(on, { force: true });
            changed = true;
        }
    }
    // Save stays disabled until something differs from what is saved, so only save a change.
    if (changed) {
        await Promise.all([settingsSaved(page), page.locator('form.bn-settings-form button[type="submit"][data-variant="primary"]').first().click()]);
    }
    for (const [slug, on] of Object.entries(want)) {
        const live = (await wp(['eval', `echo buddynext_feature_enabled( '${slug}' ) ? '1' : '0';`])).trim();
        expect(live, `${slug} is ${on ? 'on' : 'off'} after the save`).toBe(on ? '1' : '0');
    }
}

test.describe('admin / a switched-off feature leaves nothing behind', () => {
    test.setTimeout(180_000);

    test('J-873 the Announcements admin tab follows the Announcements switch', async ({ authenticatedPage: page }) => {
        await page.setViewportSize({ width: 1280, height: 900 });
        const saved = await snapshotOption('buddynext_features');
        const tabLink = page.locator('a[href*="page=buddynext-engagement"][href*="tab=announcements"]');
        const manager = page.getByText('See every announcement, feature one to the top of home, or end it early.');
        try {
            await setFeatures(page, { announcements: true });
            await page.goto(ENGAGEMENT_URL, { waitUntil: 'domcontentloaded' });
            await expect(tabLink.first()).toBeVisible();
            await page.goto(`${ENGAGEMENT_URL}&tab=announcements`, { waitUntil: 'domcontentloaded' });
            await expect(manager.first()).toBeVisible();

            await setFeatures(page, { announcements: false });
            await page.goto(ENGAGEMENT_URL, { waitUntil: 'domcontentloaded' });
            await expect(page.locator('#wpbody-content')).toBeVisible();
            await expect(tabLink).toHaveCount(0);
            // A bookmarked tab URL does not open the manager either.
            await page.goto(`${ENGAGEMENT_URL}&tab=announcements`, { waitUntil: 'domcontentloaded' });
            await expect(manager).toHaveCount(0);

            await setFeatures(page, { announcements: true });
            await page.goto(ENGAGEMENT_URL, { waitUntil: 'domcontentloaded' });
            await expect(tabLink.first()).toBeVisible();
        } finally {
            expect(await saved.restore(), 'buddynext_features left as found').toBe(true);
        }
    });

    test('J-874 Hashtags and Reactions off remove the trending card and the message React button', async ({ authenticatedPage: page }) => {
        const saved = await snapshotOption('buddynext_features');
        const p = await tablePrefix();
        const stamp = Date.now().toString().slice(-6);
        const tag = `lanternwalk${stamp}`;
        const memberLogin = `e2e_feat_${stamp}`;
        const memberId = await ensureUser(memberLogin, `${memberLogin}@bn-e2e.test`, 'Noah Castillo');
        const me = await userId(process.env.BN_TEST_USER ?? 'varundubey');
        const dm = await messagingAvailable();
        const convs: number[] = [];
        let postId = 0;

        const trendingCard = page.locator('.bn-sidebar-card').filter({ hasText: 'Trending Topics' });
        const reactBtn = page.locator('.bn-dm-msg__actions [data-bn-action="react"]');
        const wide = (page.viewportSize()?.width ?? 0) >= 1200;
        const trendingRanks = async () =>
            (await restList(page, '/hashtags/trending')).items.map((t) => String(t.slug ?? t.tag ?? t.name ?? '').toLowerCase());

        try {
            await setFeatures(page, { hashtags: true, reactions: true });
            // A tag used this week, so the card has something to show while Hashtags is on.
            const seed = await bnApi(page, 'POST', '/posts', { type: 'text', content: `Lantern walk through the old town on Friday #${tag}` });
            expect(seed.status, `seed tagged post failed: ${JSON.stringify(seed.data)}`).toBe(201);
            postId = Number((seed.data as { id?: number }).id);
            await drainQueue(['buddynext_async_index_hashtags', 'buddynext_async_index_post']);
            // One use cannot outrank a busy site's tags: link it to recent posts too (the cleanup below removes every link).
            await dbExec(
                `INSERT IGNORE INTO ${p}bn_post_hashtags (post_id, object_type, hashtag_id, created_at) SELECT r.id, 'post', h.id, UTC_TIMESTAMP() FROM (SELECT id FROM ${p}bn_posts ORDER BY id DESC LIMIT 100) r JOIN ${p}bn_hashtags h ON h.slug = '${tag}'`
            );
            await wp(['option', 'update', 'buddynext_trending_cache_version', stamp]); // drop the cached ranking
            if (dm) {
                convs.push(await seedDirectConversation(memberId, me, `Are you bringing the folding chairs tomorrow? ${stamp}`, 0));
            }

            const check = async (on: boolean) => {
                if (on) {
                    expect(await trendingRanks(), 'the trending route ranks the tag').toContain(tag);
                } else {
                    expect(await trendingRanks(), 'Hashtags off: the trending route ranks nothing').toEqual([]);
                }
                await page.goto(urls.feed, { waitUntil: 'domcontentloaded' });
                if (wide) {
                    // The rail with the card sits beside the feed on wide screens.
                    if (on) {
                        await expect(trendingCard.first()).toBeVisible({ timeout: 10_000 });
                        await expect(trendingCard.first()).toContainText(`#${tag}`);
                    } else {
                        await expect(page.locator('.bn-sidebar-card').first()).toBeVisible({ timeout: 10_000 });
                        await expect(trendingCard).toHaveCount(0);
                    }
                }
                if (dm) {
                    await page.goto(`${urls.messages}?conversation=${convs[0]}`, { waitUntil: 'domcontentloaded' });
                    await expect(page.locator('.bn-dm-msg').filter({ hasText: `folding chairs tomorrow? ${stamp}` }).first()).toBeVisible({ timeout: 10_000 });
                    await expect(reactBtn).toHaveCount(on ? 1 : 0);
                }
            };

            await check(true);
            await setFeatures(page, { hashtags: false, reactions: false });
            await check(false);
            await setFeatures(page, { hashtags: true, reactions: true });
            await check(true);
        } finally {
            const restored = await saved.restore();
            if (postId > 0) {
                await bnApi(page, 'DELETE', `/posts/${postId}`).catch(() => undefined);
            }
            await deleteConversations(convs);
            await dbExec(
                `DELETE ph FROM ${p}bn_post_hashtags ph JOIN ${p}bn_hashtags h ON h.id = ph.hashtag_id WHERE h.slug = '${tag}'; DELETE FROM ${p}bn_hashtags WHERE slug = '${tag}';`
            ).catch(() => undefined);
            await dbScalar(`DELETE FROM ${p}bn_notifications WHERE recipient_id = ${memberId} OR sender_id = ${memberId}`).catch(() => '');
            await wp(['user', 'delete', String(memberId), '--yes']).catch(() => '');
            expect(restored, 'buddynext_features left as found').toBe(true);
        }
    });
});
