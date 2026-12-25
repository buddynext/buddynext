import { test, expect, type Page } from '@playwright/test';
import { loginAs } from '../_fixtures/actor';
import {
    userId,
    ensureUser,
    getUserMeta,
    setUserMeta,
    deleteUserMeta,
    displayName,
    wp,
} from '../_fixtures/wp';
import { bnApi } from '../_fixtures/spaces-rest';
import { resolveBaseUrl } from '../_fixtures/resolve-base-url.cjs';

/**
 * Wave-1 PROFILE identity/media actions — EFFECT-BASED (J-707..J-709).
 *
 * These cover the A1 hero counterparts the MEMBER-ACTION-COVERAGE-MATRIX marks
 * MISSING — Remove avatar (DELETE /me/avatar), Remove cover (DELETE /me/cover,
 * the untested counterpart of a shipped 1.0.7 fix), and the display-name empty
 * validation path — asserting the real server effect (the meta key is cleared /
 * the empty name never persists), not just a control flip.
 *
 * The avatar/cover UPLOAD legs run through a canvas crop/reposition modal that is
 * not deterministically drivable from Playwright, so each precondition is
 * server-seeded (a custom avatar / cover meta) — which is exactly the state an
 * upload leaves — and the REMOVE counterpart is then driven end-to-end through
 * the UI and verified in the DB. Remove is the leg the matrix flags as MISSING.
 *
 * Actor: A = varundubey (owner, admin). Self-cleaning: every test restores A's
 * avatar/cover/name meta to empty (or original) so reruns are idempotent.
 *
 * A second actor, B = bn_e2e_target (a plain subscriber), repeats the avatar and
 * cover REMOVE legs on their OWN profile at phone width — the same MISSING legs
 * the matrix flags, but as a real member, not an admin owner. No CAPABILITIES.md
 * row distinguishes "own profile as admin" from "own profile as member", so this
 * closes the (capability, member) cell the role-coverage gate checks for.
 *
 * Selectors are declared locally (repo rule) from templates/parts/profile-edit-hero.php.
 *
 * Covers: cap-give-members-a-profile-with-custom-fields, cap-set-your-own-display-name-avatar-cover-photo-and-headline
 * Roles: admin, member
 * Note: loose fit - avatar/cover/display-name are core identity fields, not
 * custom profile fields, but they round-trip through the same /me/profile +
 * /me/avatar + /me/cover surface; no closer CAPABILITIES.md row exists.
 */

const A_LOGIN = process.env.BN_TEST_USER ?? 'varundubey';
const B_LOGIN = process.env.BN_TEST_OTHER_USER ?? 'bn_e2e_target';
const B_EMAIL = 'bn_e2e_target@example.com';
const B_NAME = 'Jordan Ellis';
// Real images the plugin ships, served by the site under test. A URL on a host that does
// not resolve kept WebKit's load event waiting forever (every iPhone/iPad run timed out).
const SITE = new URL(resolveBaseUrl() ?? 'http://localhost').origin;
const SEED_AVATAR = `${SITE}/wp-content/plugins/buddynext/assets/images/pwa/icon-192.png`;
const SEED_COVER = `${SITE}/wp-content/plugins/buddynext/assets/demo/covers/cover-01.webp`;

const editUrl = (login: string) => `/members/${login}/edit/`;
const memberUrl = (login: string) => `/members/${login}/`;

const AVATAR_REMOVE = '.bn-ep-avatar-remove';
const COVER_REMOVE = '.bn-ep-cover-remove';
const NAME_INPUT = '#bn-ep-name';
const NAME_ERROR = '#bn-ep-error-display_name';
const SAVE_BTN = '.bn-ep-save-actions button[type="submit"]';
// bnConfirm() builds a dynamic modal; its confirm button carries the "Remove"
// label from removeAvatar()/removeCover().
const CONFIRM_REMOVE = '.bn-modal-backdrop [role="dialog"] button:has-text("Remove")';

let A_ID = 0;
let B_ID = 0;

/** GET /me/profile for the page's member: what the hero and the app render from. */
async function meProfile(page: Page): Promise<{ display_name?: string; avatar_url?: string; cover_url?: string }> {
    const r = await bnApi(page, 'GET', '/me/profile');
    expect(r.status, 'GET /me/profile').toBe(200);
    return (r.data ?? {}) as { display_name?: string; avatar_url?: string; cover_url?: string };
}

test.beforeAll(async () => {
    A_ID = await userId(A_LOGIN);
    B_ID = await ensureUser(B_LOGIN, B_EMAIL, B_NAME);
    expect(A_ID, `actor "${A_LOGIN}" must exist`).toBeGreaterThan(0);
    expect(B_ID, `member "${B_LOGIN}" must exist`).toBeGreaterThan(0);
    await setUserMeta(B_ID, 'bn_onboarding_complete', '1');
});

test.describe('profile / identity + media actions (effect-based)', () => {
    test('J-707 remove avatar reverts to initials (DELETE /me/avatar + meta cleared)', async ({
        page,
    }) => {
        // Seed a custom avatar so the Remove control is exposed (it is hidden
        // unless bn_avatar is set — the same gate the UI uses).
        await setUserMeta(A_ID, 'bn_avatar', SEED_AVATAR);
        try {
            await loginAs(page, A_LOGIN);
            await page.goto(editUrl(A_LOGIN));

            const remove = page.locator(AVATAR_REMOVE).first();
            await expect(remove, 'custom avatar must expose the Remove control').toBeVisible();

            await remove.click();
            await Promise.all([
                page.waitForResponse(
                    (r) => /\/avatar\b/.test(r.url()) && r.request().method() === 'DELETE',
                    { timeout: 10_000 }
                ),
                page.locator(CONFIRM_REMOVE).first().click(),
            ]);

            // Effect: the custom-avatar meta is cleared server-side.
            expect(
                await getUserMeta(A_ID, 'bn_avatar'),
                'remove avatar must clear the bn_avatar meta'
            ).toBe('');
            // EFFECT: the profile route stops serving the removed image (back to the generated default).
            expect(String((await meProfile(page)).avatar_url ?? ''), 'GET /me/profile avatar_url').not.toContain(SEED_AVATAR);

            // UI: the Remove control retires (no custom avatar left).
            await expect(page.locator(AVATAR_REMOVE).first()).toBeHidden();

            // Reload — the control stays retired (persisted, not optimistic).
            await page.reload();
            await expect(page.locator(AVATAR_REMOVE).first()).toBeHidden();
        } finally {
            await deleteUserMeta(A_ID, 'bn_avatar');
        }
    });

    test('J-708 cover shows then remove reverts it (DELETE /me/cover + meta cleared)', async ({
        page,
    }) => {
        // Seed a cover (the state an upload leaves).
        await setUserMeta(A_ID, 'buddynext_cover_url', SEED_COVER);
        try {
            await loginAs(page, A_LOGIN);

            // Cover shows on the public hero.
            await page.goto(memberUrl(A_LOGIN));
            await expect(
                page.locator('.bn-pf-cover--has-image').first(),
                'seeded cover must render on the public hero'
            ).toBeVisible();

            // Remove via the edit hero.
            await page.goto(editUrl(A_LOGIN));
            const remove = page.locator(COVER_REMOVE).first();
            await expect(remove, 'a cover must expose the Remove control').toBeVisible();

            await remove.click();
            await Promise.all([
                page.waitForResponse(
                    (r) => /\/cover\b/.test(r.url()) && r.request().method() === 'DELETE',
                    { timeout: 10_000 }
                ),
                page.locator(CONFIRM_REMOVE).first().click(),
            ]);

            // Effect: the cover meta is cleared server-side.
            expect(
                await getUserMeta(A_ID, 'buddynext_cover_url'),
                'remove cover must clear the buddynext_cover_url meta'
            ).toBe('');
            // EFFECT: the profile route reports no cover at all.
            expect(String((await meProfile(page)).cover_url ?? ''), 'GET /me/profile cover_url').toBe('');

            // UI: the Remove control retires.
            await expect(page.locator(COVER_REMOVE).first()).toBeHidden();

            // Reload the public hero — the cover image is gone (reverted).
            await page.goto(memberUrl(A_LOGIN));
            await expect(page.locator('.bn-pf-cover--has-image')).toHaveCount(0);
        } finally {
            await deleteUserMeta(A_ID, 'buddynext_cover_url');
        }
    });

    test('J-709 empty display name is rejected and never persists', async ({ page }) => {
        const original = await displayName(A_ID);
        expect(original.length, 'actor must start with a display name').toBeGreaterThan(0);

        try {
            await loginAs(page, A_LOGIN);
            await page.goto(editUrl(A_LOGIN));

            const name = page.locator(NAME_INPUT);
            await expect(name).toBeVisible();
            await name.fill('');

            await page.locator(SAVE_BTN).first().click();

            // The required-field guard surfaces an inline validation error...
            const error = page.locator(NAME_ERROR);
            await expect(error).toBeVisible();
            await expect(error).toHaveText(/required/i);

            // ...and the empty value is NOT written: the DB name is unchanged.
            expect(
                await displayName(A_ID),
                'empty name must not overwrite the stored display name'
            ).toBe(original);
            // EFFECT: the profile route still names the member as before.
            expect((await meProfile(page)).display_name, 'GET /me/profile display_name').toBe(original);

            // Reload — the field still shows the original name (nothing persisted).
            await page.goto(editUrl(A_LOGIN));
            await expect(page.locator(NAME_INPUT)).toHaveValue(original);
        } finally {
            // Defensive restore in case a regression let the empty value through.
            const now = await displayName(A_ID);
            if (now !== original) {
                await wp(['user', 'update', String(A_ID), `--display_name=${original}`]);
            }
        }
    });

    /**
     * J-707-member — a plain MEMBER (not the admin owner) removes their own
     * avatar and the effect holds, at phone width. Same DELETE /me/avatar path
     * as J-707, walked as B (subscriber) on B's own profile.
     */
    test('J-707-member a plain member removes their own avatar (mobile 390px)', async ({ page }) => {
        await setUserMeta(B_ID, 'bn_avatar', SEED_AVATAR);
        try {
            await page.setViewportSize({ width: 390, height: 844 });
            await loginAs(page, B_LOGIN);
            await page.goto(editUrl(B_LOGIN));

            const remove = page.locator(AVATAR_REMOVE).first();
            await expect(remove, 'custom avatar must expose the Remove control').toBeVisible();

            await remove.click();
            await Promise.all([
                page.waitForResponse(
                    (r) => /\/avatar\b/.test(r.url()) && r.request().method() === 'DELETE',
                    { timeout: 10_000 }
                ),
                page.locator(CONFIRM_REMOVE).first().click(),
            ]);

            // Effect: the custom-avatar meta is cleared server-side for the member.
            expect(
                await getUserMeta(B_ID, 'bn_avatar'),
                'remove avatar must clear the bn_avatar meta for a plain member'
            ).toBe('');
            // EFFECT: the profile route stops serving the removed image (back to the generated default).
            expect(String((await meProfile(page)).avatar_url ?? ''), 'GET /me/profile avatar_url').not.toContain(SEED_AVATAR);

            await expect(page.locator(AVATAR_REMOVE).first()).toBeHidden();
            await page.reload();
            await expect(page.locator(AVATAR_REMOVE).first()).toBeHidden();
        } finally {
            await deleteUserMeta(B_ID, 'bn_avatar');
        }
    });

    /**
     * J-708-member — a plain MEMBER removes their own cover photo and the public
     * hero reverts, at phone width. Same DELETE /me/cover path as J-708, walked
     * as B (subscriber) on B's own profile.
     */
    test('J-708-member a plain member removes their own cover photo (mobile 390px)', async ({ page }) => {
        await setUserMeta(B_ID, 'buddynext_cover_url', SEED_COVER);
        try {
            await page.setViewportSize({ width: 390, height: 844 });
            await loginAs(page, B_LOGIN);

            await page.goto(memberUrl(B_LOGIN));
            await expect(
                page.locator('.bn-pf-cover--has-image').first(),
                'seeded cover must render on the member\'s own public hero'
            ).toBeVisible();

            await page.goto(editUrl(B_LOGIN));
            const remove = page.locator(COVER_REMOVE).first();
            await expect(remove, 'a cover must expose the Remove control').toBeVisible();

            await remove.click();
            await Promise.all([
                page.waitForResponse(
                    (r) => /\/cover\b/.test(r.url()) && r.request().method() === 'DELETE',
                    { timeout: 10_000 }
                ),
                page.locator(CONFIRM_REMOVE).first().click(),
            ]);

            // Effect: the cover meta is cleared server-side for the member.
            expect(
                await getUserMeta(B_ID, 'buddynext_cover_url'),
                'remove cover must clear the buddynext_cover_url meta for a plain member'
            ).toBe('');
            // EFFECT: the profile route reports no cover at all.
            expect(String((await meProfile(page)).cover_url ?? ''), 'GET /me/profile cover_url').toBe('');

            await expect(page.locator(COVER_REMOVE).first()).toBeHidden();
            await page.goto(memberUrl(B_LOGIN));
            await expect(page.locator('.bn-pf-cover--has-image')).toHaveCount(0);
        } finally {
            await deleteUserMeta(B_ID, 'buddynext_cover_url');
        }
    });
});
