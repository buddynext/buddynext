import { test, expect } from '../_fixtures/auth.fixture';
import { sel, urls } from '../_fixtures/selectors';
import { loginAs } from '../_fixtures/actor';
import { bnApi, ensureOnboarded } from '../_fixtures/spaces-rest';
import { dbScalar, ensureUser, tablePrefix, wp } from '../_fixtures/wp';

/**
 * J-876-profile-unavailable-neutral-page.
 *
 * Covers: cap-block-another-member
 * Roles: member
 *
 * A profile that is missing, or hidden from the viewer because its member blocked them,
 * opens one neutral page inside the community layout: "This profile isn't available",
 * a 404 status and a Browse members link to the directory. Never the theme's 404 page,
 * and nothing that names the member, so a hidden profile is never confirmed.
 *
 * Counterparts: before the block the viewer sees the profile; the member sees their
 * own profile while blocking. Throwaway members, removed in `finally`.
 */
test.describe('profile / unavailable profile (J-876)', () => {
    test.setTimeout(120_000);

    test('J-876 a blocked or missing profile shows the neutral page in the community layout', async ({ page }) => {
        const p = await tablePrefix();
        const stamp = Date.now().toString().slice(-7);
        const owner = { login: `e2e_hide_${stamp}`, name: 'Marguerite Okonkwo' };
        const viewer = { login: `e2e_view_${stamp}` };
        const ownerId = await ensureUser(owner.login, `${owner.login}@bn-e2e.test`, owner.name);
        const viewerId = await ensureUser(viewer.login, `${viewer.login}@bn-e2e.test`, 'Sam Whitaker');
        const slug = (await wp(['user', 'get', String(ownerId), '--field=user_nicename'])).trim();
        const unavailable = page.locator('.bn-profile-unavailable');

        const expectNeutral = async (path: string) => {
            const res = await page.goto(path, { waitUntil: 'domcontentloaded' });
            expect(res?.status(), `${path} answers 404`).toBe(404);
            await expect(page.locator(sel.app).first(), 'rendered inside the community layout').toBeVisible();
            await expect(unavailable).toBeVisible();
            await expect(unavailable).toContainText("This profile isn't available");
            const browse = unavailable.getByRole('link', { name: 'Browse members' });
            await expect(browse).toBeVisible();
            expect(new URL((await browse.getAttribute('href')) ?? '', page.url()).pathname).toBe(urls.members);
            // Names nobody: no display name, no hero, no theme 404.
            await expect(page.locator('main, #main, .bn-app').first()).not.toContainText(owner.name);
            await expect(page.locator('.bn-pf-cover, .bn-profile-header__name')).toHaveCount(0);
            await expect(page.locator('body.error404 .error-404, .not-found .page-title')).toHaveCount(0);
            return (await unavailable.innerText()).trim();
        };

        try {
            // Before any block, the viewer opens the profile normally.
            await loginAs(page, viewer.login);
            await ensureOnboarded(page);
            const open = await page.goto(urls.member(slug), { waitUntil: 'domcontentloaded' });
            expect(open?.status()).toBe(200);
            await expect(page.getByText(owner.name).first()).toBeVisible();
            await expect(unavailable).toHaveCount(0);

            // The member blocks the viewer.
            await loginAs(page, owner.login);
            await ensureOnboarded(page);
            expect((await bnApi(page, 'POST', `/users/${viewerId}/block`)).status).toBeLessThan(300);
            // The member still sees their own profile.
            expect((await page.goto(urls.member(slug), { waitUntil: 'domcontentloaded' }))?.status()).toBe(200);
            await expect(unavailable).toHaveCount(0);

            // The blocked viewer gets the neutral page, identical to a member who does not exist.
            await loginAs(page, viewer.login);
            const hidden = await expectNeutral(urls.member(slug));
            const missing = await expectNeutral(urls.member(`no-such-member-${stamp}`));
            expect(hidden, 'a hidden profile reads exactly like a missing one').toBe(missing);

            // Browse members leads to the directory.
            await unavailable.getByRole('link', { name: 'Browse members' }).click();
            await expect(page).toHaveURL(new RegExp(`${urls.members}?$`));
        } finally {
            await dbScalar(`DELETE FROM ${p}bn_blocks WHERE blocker_id IN (${ownerId},${viewerId}) OR blocked_id IN (${ownerId},${viewerId})`).catch(() => '');
            await dbScalar(`DELETE FROM ${p}bn_notifications WHERE recipient_id IN (${ownerId},${viewerId}) OR sender_id IN (${ownerId},${viewerId})`).catch(() => '');
            await wp(['user', 'delete', String(ownerId), String(viewerId), '--yes']).catch(() => '');
        }
    });
});
