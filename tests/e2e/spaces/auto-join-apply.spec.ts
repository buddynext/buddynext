import { test, expect } from '../_fixtures/auth.fixture';
import { bnApi, createSpaceApi, deleteSpaceApi, ensureOnboarded, loginContextAs, type SpaceRow } from '../_fixtures/spaces-rest';
import { dbCount, dbScalar, ensureUser, tablePrefix, wp } from '../_fixtures/wp';

/**
 * J-870-space-auto-join-apply-existing.
 *
 * Covers: cap-group-content-into-spaces
 * Roles: admin, member
 *
 * A site admin switches auto-join on for a Space that already exists. The members
 * who signed up earlier are outside it; Space settings > Permissions offers
 * "Add N existing members now", N being exactly the members the run can add.
 *
 * EFFECT (not presence):
 * - the button names N = the matching members not yet in the Space (here 2, scoped
 *   by a throwaway member type so the run never touches the site's real members);
 * - the confirm dialog opens; confirming adds those N as active members (DB rows);
 * - after the reload the panel says everyone is already in the Space and the button is gone;
 * - the Space owner (a plain member, not the admin) gets ONE summary notice, read
 *   through their own notifications REST route with the count and Space name;
 * - the owner never sees the button (site admins only), and with auto-join off the
 *   admin does not see it either.
 *
 * Leave-as-found: the Space, its notices, the member type, its assignments and the
 * three throwaway members are removed in `finally`.
 */
test.describe('spaces / auto-join adds existing members (J-870)', () => {
    test.setTimeout(180_000);

    test('J-870 admin adds the existing matching members once; owner gets one notice', async ({ authenticatedPage: page, browser, baseURL }) => {
        const stamp = Date.now().toString().slice(-7);
        const p = await tablePrefix();
        const typeSlug = `e2eaj${stamp}`;
        const ownerLogin = `e2e_aj_owner_${stamp}`;
        const memberLogins = [`e2e_aj_m1_${stamp}`, `e2e_aj_m2_${stamp}`];
        const ownerId = await ensureUser(ownerLogin, `${ownerLogin}@bn-e2e.test`, 'Priya Raman');
        const memberIds = [
            await ensureUser(memberLogins[0], `${memberLogins[0]}@bn-e2e.test`, 'Tomas Lindqvist'),
            await ensureUser(memberLogins[1], `${memberLogins[1]}@bn-e2e.test`, 'Amara Okafor'),
        ];
        // Through the service, so its cached type list (which the Space field sanitizer reads) knows the type.
        const typeId = Number(
            await wp(['eval', `$r = buddynext_service( 'member_types' )->create( array( 'slug' => '${typeSlug}', 'name' => 'Garden volunteers ${stamp}', 'show_in_dir' => 0 ) ); echo is_wp_error( $r ) ? 0 : (int) $r;`])
        );
        expect(typeId, 'throwaway member type was not created').toBeGreaterThan(0);
        for (const id of memberIds) {
            await wp(['eval', `buddynext_service( 'member_types' )->assign_type( ${id}, ${typeId} ); echo 'ok';`]);
        }

        const owner = await loginContextAs(browser, baseURL, ownerLogin);
        let space: SpaceRow | null = null;
        try {
            await ensureOnboarded(owner.page);
            space = await createSpaceApi(owner.page, { name: `Riverside Gardeners ${stamp}`, type: 'open' });
            const sid = space.id;
            const settingsUrl = `/spaces/${space.slug}/settings/?bn_stab=permissions`;
            const setMeta = (key: string, value: string) => wp(['eval', `update_space_meta( ${sid}, '${key}', '${value}' ); echo 'ok';`]);
            const applyBtn = page.locator('[data-bn-auto-join-apply]');
            const panel = page.locator('.bn-space-settings__field--sub').filter({ hasText: 'Existing members' });
            const activeMembers = () => dbCount(`SELECT COUNT(*) FROM ${p}bn_space_members WHERE space_id=${sid} AND status='active' AND user_id IN (${memberIds.join(',')})`);

            // Auto-join off: the admin is offered nothing.
            await page.goto(settingsUrl);
            await expect(page.locator('select[name="who_can_post"]')).toBeVisible({ timeout: 10_000 });
            await expect(applyBtn).toHaveCount(0);

            // Auto-join on, scoped to the throwaway type: exactly the two typed members match.
            await setMeta('auto_join_member_types', typeSlug);
            await setMeta('auto_join_on_signup', '1');
            const before = await bnApi(page, 'GET', `/spaces/${sid}/auto-join/apply`);
            expect(before.status).toBe(200);
            expect(before.data).toMatchObject({ enabled: true, running: false, pending: 2 });

            await page.goto(settingsUrl);
            await expect(applyBtn).toBeVisible({ timeout: 10_000 });
            await expect(applyBtn).toHaveText(/Add 2 existing members now/);
            expect(await activeMembers()).toBe(0);

            // The owner is a plain member: no button, no "Existing members" field.
            await owner.page.goto(settingsUrl);
            await expect(owner.page.locator('select[name="who_can_post"]')).toBeVisible({ timeout: 10_000 });
            await expect(owner.page.locator('[data-bn-auto-join-apply]')).toHaveCount(0);
            await expect(owner.page.getByText('Existing members', { exact: true })).toHaveCount(0);
            // And the route refuses them, so hiding the button is not the only guard.
            expect((await bnApi(owner.page, 'POST', `/spaces/${sid}/auto-join/apply`)).status).toBe(403);
            expect(await activeMembers()).toBe(0);

            // Cancel in the dialog adds nobody.
            await applyBtn.click();
            const dialog = page.getByRole('dialog').filter({ hasText: 'Add existing members to this space?' });
            await expect(dialog).toBeVisible();
            await dialog.getByRole('button', { name: 'Cancel' }).click();
            await expect(dialog).toBeHidden();
            expect(await activeMembers()).toBe(0);

            // Confirm: both are added, the page reloads with the outcome.
            await applyBtn.click();
            await expect(dialog).toBeVisible();
            await Promise.all([page.waitForEvent('load'), dialog.getByRole('button', { name: 'Add members' }).click()]);
            await expect(page.getByText('Existing members added.')).toBeVisible({ timeout: 10_000 });
            expect(await activeMembers()).toBe(2);
            await expect(applyBtn).toHaveCount(0);
            await expect(panel).toContainText('Every existing member who matches auto-join is already in this space.');
            const after = await bnApi(page, 'GET', `/spaces/${sid}/auto-join/apply`);
            expect(after.data).toMatchObject({ pending: 0, running: false });

            // The owner gets one summary notice, not one per member.
            expect(
                await dbCount(`SELECT COUNT(*) FROM ${p}bn_notifications WHERE recipient_id=${ownerId} AND type='bn.space_join' AND object_id=${sid}`)
            ).toBe(1);
            const notes = await bnApi(owner.page, 'GET', '/me/notifications?per_page=20');
            expect(JSON.stringify(notes.data)).toContain(`2 existing members were added to Riverside Gardeners ${stamp} by auto-join.`);

            // Auto-join off again: the field and button are gone for the admin.
            await setMeta('auto_join_on_signup', '0');
            await page.goto(settingsUrl);
            await expect(page.locator('select[name="who_can_post"]')).toBeVisible({ timeout: 10_000 });
            await expect(applyBtn).toHaveCount(0);
            await expect(panel).toHaveCount(0);
        } finally {
            if (space) {
                await deleteSpaceApi(page, space.id);
                await dbScalar(`DELETE FROM ${p}bn_notifications WHERE object_type='space' AND object_id=${space.id}`).catch(() => '');
            }
            await owner.ctx.close();
            await wp(['eval', `buddynext_service( 'member_types' )->delete( ${typeId} ); echo 'ok';`]).catch(() => '');
            await wp(['user', 'delete', String(ownerId), ...memberIds.map(String), '--yes']).catch(() => '');
        }
    });
});
