import { test, expect, type Page } from '@playwright/test';
import { loginAs } from '../_fixtures/actor';
import {
    ensureUser,
    userId,
    resetPair,
    dbCount,
    tablePrefix,
    setUserMeta,
} from '../_fixtures/wp';
import { bnApi } from '../_fixtures/spaces-rest';

/** Connection state between the page's member and `uid`, per the route the hero hydrates from. */
async function connectionState(page: Page, uid: number): Promise<string> {
    const r = await bnApi(page, 'GET', `/users/${uid}/connection/status`);
    expect(r.status, `GET /users/${uid}/connection/status`).toBe(200);
    return String(((r.data ?? {}) as { connection?: { state?: string } }).connection?.state ?? '');
}

/** Whether the page's member follows `uid`, per the follow status route. */
async function isFollowing(page: Page, uid: number): Promise<boolean> {
    const r = await bnApi(page, 'GET', `/users/${uid}/follow/status`);
    expect(r.status, `GET /users/${uid}/follow/status`).toBe(200);
    return Boolean(((r.data ?? {}) as { is_following?: boolean }).is_following);
}

/** The `ids` list of a relationship route (/me/blocked, /me/muted, /me/connections). */
async function relationIds(page: Page, path: string): Promise<number[]> {
    const r = await bnApi(page, 'GET', path);
    expect(r.status, `GET ${path}`).toBe(200);
    return (((r.data ?? {}) as { ids?: unknown[] }).ids ?? []).map(Number);
}

/**
 * Wave-1 PROFILE social-graph actions — EFFECT-BASED (J-700..J-706).
 *
 * The existing Follow/Connect/Mute specs are WEAK: they assert only that a
 * control mutates its own label/class, which passes even when the REST write
 * silently 500s while the JS flips optimistically. Every test here instead
 * asserts the REAL server consequence — the relationship row is created or
 * removed in the BuddyNext custom tables (wp_bn_follows / _connections /
 * _blocks / _reports) — read back over WP-CLI AFTER the action. A silent REST
 * failure leaves the DB unchanged and fails the test, which is the whole point.
 *
 * Actor model: A = varundubey (owner of the acting session), B = a dedicated
 * seeded member (bn_e2e_target). Most A4 actions target ANOTHER member, and two
 * (connection accept/decline) require B to respond, so the spec switches actors
 * with ?autologin=<login> (cookies cleared between switches — the mu-plugin
 * refuses to swap an existing session). Every test resets the A<->B pair first,
 * so reruns are idempotent regardless of how the previous run exited.
 *
 * Selectors are declared locally (per repo rule: do not edit shared selectors.ts).
 * These read the LIVE profile-hero markup (templates/parts/profile-hero.php) and
 * its report/block modals (templates/partials/*.php).
 *
 * Covers: cap-follow-people-and-connect-mutually, cap-block-another-member, cap-mute-a-member-s-posts-without-blocking-them
 * cap-let-members-report-content
 * Roles: admin, member
 * Note: J-700/J-703 (follow/disconnect) and J-704/J-706 (block/mute) run as
 * admin only; J-701/J-702 (connection accept/decline) switch to B via
 * loginAs, exercising member; mute (J-706) is pinned against
 * block-another-member as the closest existing promise (no separate "mute"
 * row exists).
 */

const A_LOGIN = process.env.BN_TEST_USER ?? 'varundubey';
const B_LOGIN = process.env.BN_TEST_OTHER_USER ?? 'bn_e2e_target';
const B_EMAIL = 'bn_e2e_target@example.com';
const B_NAME = 'Jordan Ellis';

// ---- profile-hero action selectors (live markup) --------------------------
const HERO = '.bn-pf-hero';
const MORE_WRAP = '.bn-more-menu-wrap';
const MORE_TRIGGER = '.bn-pf-more-trigger';
// One control, not two. `actions.follow` and `actions.unfollow` do not exist
// anywhere in the plugin - every follow control in every template emits
// `actions.toggleFollow`, and expresses which way it will go through
// aria-pressed (and its accessible name). The old selectors matched nothing,
// so this spec failed at the FIRST assertion and never reached the unfollow
// behaviour it is named for.
//
// The spec reloads before each assertion, so the server-rendered aria-pressed
// is authoritative at the point it is read.
const TOGGLE_FOLLOW = 'button[data-wp-on--click="actions.toggleFollow"]';
const FOLLOW_BTN = `${TOGGLE_FOLLOW}[aria-pressed="false"]`;
const UNFOLLOW_BTN = `${TOGGLE_FOLLOW}[aria-pressed="true"]`;
const CONNECT_BTN = 'button[data-wp-on--click="actions.connect"]';
const ACCEPT_BTN = 'button[data-wp-on--click="actions.acceptRequest"]';
const DECLINE_BTN = 'button[data-wp-on--click="actions.declineRequest"]';
const DISCONNECT_BTN = 'button[data-wp-on--click="actions.disconnectUser"]';
const MUTE_ITEM = 'button[data-wp-on--click="actions.toggleMute"]';
const BLOCK_ITEM = 'button[data-wp-on--click="actions.toggleBlock"]';
const REPORT_ITEM = 'button[data-wp-on--click="actions.openReport"]';
// Block and report use the shared dialogs (bnBlockConfirm / bnReportDialog): one modal
// panel, the confirm action is the last button in its footer.
// :visible because the profile page also carries the (closed) share modal's panel.
const DIALOG = '.bn-modal__panel[role="dialog"]:visible';
const DIALOG_CONFIRM = `${DIALOG} .bn-modal__foot .bn-btn:last-child`;

const memberUrl = (login: string) => `/members/${login}/`;
const SETTINGS_PRIVACY = '/settings/privacy/';

let A_ID = 0;
let B_ID = 0;

test.beforeAll(async () => {
    B_ID = await ensureUser(B_LOGIN, B_EMAIL, B_NAME);
    A_ID = await userId(A_LOGIN);
    expect(A_ID, `actor "${A_LOGIN}" must exist`).toBeGreaterThan(0);
    expect(B_ID, `target "${B_LOGIN}" must exist`).toBeGreaterThan(0);
    // A fresh member is otherwise force-redirected to the onboarding hub, so B's
    // profile view (needed for the accept/decline response flow) never renders
    // the hero. Mark B onboarded so it lands on real pages.
    await setUserMeta(B_ID, 'bn_onboarding_complete', '1');
});

/** Open the profile-hero kebab and return the More-menu wrapper locator. */
async function openMoreMenu(page: Page) {
    const wrap = page.locator(MORE_WRAP);
    await expect(wrap).toBeVisible();
    await page.locator(MORE_TRIGGER).click();
    return wrap;
}

/** DB truth helpers. */
async function followCount() {
    const p = await tablePrefix();
    return dbCount(
        `SELECT COUNT(*) FROM ${p}bn_follows WHERE follower_id=${A_ID} AND following_id=${B_ID}`
    );
}
async function connectionCount(status: string, requester: number, recipient: number) {
    const p = await tablePrefix();
    return dbCount(
        `SELECT COUNT(*) FROM ${p}bn_connections WHERE requester_id=${requester} AND recipient_id=${recipient} AND status='${status}'`
    );
}
async function blockTypeCount(type: 'block' | 'mute' | 'restrict') {
    const p = await tablePrefix();
    return dbCount(
        `SELECT COUNT(*) FROM ${p}bn_blocks WHERE blocker_id=${A_ID} AND blocked_id=${B_ID} AND type='${type}'`
    );
}
async function reportCount() {
    const p = await tablePrefix();
    return dbCount(
        `SELECT COUNT(*) FROM ${p}bn_reports WHERE reporter_id=${A_ID} AND object_type='user' AND object_id=${B_ID}`
    );
}

test.describe('profile / social-graph actions (effect-based)', () => {
    test.beforeEach(async () => {
        await resetPair(A_ID, B_ID);
    });

    test.afterAll(async () => {
        await resetPair(A_ID, B_ID);
    });

    test('J-700 unfollow removes the follow relationship (reload + DB confirm)', async ({
        page,
    }) => {
        await loginAs(page, A_LOGIN);
        await page.goto(memberUrl(B_LOGIN));
        const hero = page.locator(HERO).first();
        await expect(hero).toBeVisible();

        // --- Follow (precondition, but its effect is asserted too) ---
        const follow = hero.locator(FOLLOW_BTN).first();
        await expect(follow).toBeVisible();
        await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.url().includes(`/users/${B_ID}/follow`) &&
                    r.request().method() === 'POST',
                { timeout: 10_000 }
            ),
            follow.click(),
        ]);
        expect(await followCount(), 'follow must create a wp_bn_follows row').toBe(1);
        // EFFECT: the follow status route and B's followers list both say A follows B.
        expect(await isFollowing(page, B_ID), 'follow/status after follow').toBe(true);
        expect(await relationIds(page, `/users/${B_ID}/followers?per_page=50`), 'A is in B\'s followers per the route').toContain(A_ID);

        // Reload — server truth now renders the "Following" state.
        await page.reload();
        const following = hero.locator(UNFOLLOW_BTN).filter({ hasText: 'Following' }).first();
        await expect(following).toBeVisible();
        await expect(hero.locator(FOLLOW_BTN).first()).toBeHidden();

        // --- Unfollow (the action under test) ---
        await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.url().includes(`/users/${B_ID}/follow`) &&
                    r.request().method() === 'DELETE',
                { timeout: 10_000 }
            ),
            following.click(),
        ]);
        expect(await followCount(), 'unfollow must remove the wp_bn_follows row').toBe(0);
        // EFFECT: the routes agree the relationship is gone.
        expect(await isFollowing(page, B_ID), 'follow/status after unfollow').toBe(false);
        expect(await relationIds(page, `/users/${B_ID}/followers?per_page=50`), 'A is no longer in B\'s followers').not.toContain(A_ID);

        // Reload — Follow CTA is back, proving the removal persisted server-side.
        await page.reload();
        await expect(hero.locator(FOLLOW_BTN).first()).toBeVisible();
    });

    test('J-701 connection accept links both members (DB confirm)', async ({ page }) => {
        // A sends the request.
        await loginAs(page, A_LOGIN);
        await page.goto(memberUrl(B_LOGIN));
        const heroB = page.locator(HERO).first();
        await expect(heroB).toBeVisible();
        await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.url().includes(`/users/${B_ID}/connect`) &&
                    r.request().method() === 'POST',
                { timeout: 10_000 }
            ),
            heroB.locator(CONNECT_BTN).first().click(),
        ]);
        expect(await connectionCount('pending', A_ID, B_ID), 'connect must create a pending row').toBe(1);
        expect(await connectionState(page, B_ID), 'A reads the request as pending-sent').toBe('pending-sent');

        // B accepts.
        await loginAs(page, B_LOGIN);
        await page.goto(memberUrl(A_LOGIN));
        const heroA = page.locator(HERO).first();
        await expect(heroA).toBeVisible();
        const accept = heroA.locator(ACCEPT_BTN).first();
        await expect(accept).toBeVisible();
        await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.url().includes(`/users/${A_ID}/connect/accept`) &&
                    r.request().method() === 'POST',
                { timeout: 10_000 }
            ),
            accept.click(),
        ]);
        expect(await connectionCount('accepted', A_ID, B_ID), 'accept must flip the row to accepted').toBe(1);
        expect(await connectionCount('pending', A_ID, B_ID), 'no pending row should remain').toBe(0);
        // EFFECT: both sides of the link read as accepted through REST: B's status for
        // A, and A in B's connections list.
        expect(await connectionState(page, A_ID), 'B reads the pair as accepted').toBe('accepted');
        expect(await relationIds(page, '/me/connections?per_page=50'), 'A is in B\'s connections').toContain(A_ID);

        // Reload — B now sees the Connected/Disconnect control (server truth).
        await page.reload();
        await expect(page.locator(HERO).first().locator(DISCONNECT_BTN).first()).toBeVisible();
    });

    test('J-702 connection decline clears the request without connecting', async ({ page }) => {
        // A sends the request.
        await loginAs(page, A_LOGIN);
        await page.goto(memberUrl(B_LOGIN));
        await expect(page.locator(HERO).first()).toBeVisible();
        await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.url().includes(`/users/${B_ID}/connect`) &&
                    r.request().method() === 'POST',
                { timeout: 10_000 }
            ),
            page.locator(HERO).first().locator(CONNECT_BTN).first().click(),
        ]);
        expect(await connectionCount('pending', A_ID, B_ID)).toBe(1);

        // B declines.
        await loginAs(page, B_LOGIN);
        await page.goto(memberUrl(A_LOGIN));
        const heroA = page.locator(HERO).first();
        const decline = heroA.locator(DECLINE_BTN).first();
        await expect(decline).toBeVisible();
        expect(await connectionState(page, A_ID), 'B reads the request as pending-received before declining').toBe('pending-received');
        await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.url().includes(`/users/${A_ID}/connect/decline`) &&
                    r.request().method() === 'POST',
                { timeout: 10_000 }
            ),
            decline.click(),
        ]);
        expect(await connectionCount('accepted', A_ID, B_ID), 'decline must NOT connect').toBe(0);
        expect(await connectionCount('pending', A_ID, B_ID), 'decline must clear the pending row').toBe(0);
        // EFFECT: B's inbox no longer holds the request and the pair is not connected.
        expect(await relationIds(page, '/me/connection-requests'), 'the declined request left B\'s inbox').not.toContain(A_ID);
        expect(await relationIds(page, '/me/connections?per_page=50'), 'decline did not connect the pair').not.toContain(A_ID);
        expect(await connectionState(page, A_ID), 'B no longer reads a request waiting').not.toBe('pending-received');
    });

    test('J-703 disconnect reverts a connected pair to not-connected', async ({ page }) => {
        // Build an accepted connection through the real UI (A request -> B accept).
        await loginAs(page, A_LOGIN);
        await page.goto(memberUrl(B_LOGIN));
        await expect(page.locator(HERO).first()).toBeVisible();
        await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.url().includes(`/users/${B_ID}/connect`) &&
                    r.request().method() === 'POST',
                { timeout: 10_000 }
            ),
            page.locator(HERO).first().locator(CONNECT_BTN).first().click(),
        ]);
        await loginAs(page, B_LOGIN);
        await page.goto(memberUrl(A_LOGIN));
        await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.url().includes(`/users/${A_ID}/connect/accept`) &&
                    r.request().method() === 'POST',
                { timeout: 10_000 }
            ),
            page.locator(HERO).first().locator(ACCEPT_BTN).first().click(),
        ]);
        expect(await connectionCount('accepted', A_ID, B_ID), 'precondition: pair connected').toBe(1);

        // A disconnects (the action under test).
        await loginAs(page, A_LOGIN);
        await page.goto(memberUrl(B_LOGIN));
        const heroB = page.locator(HERO).first();
        const disconnect = heroB.locator(DISCONNECT_BTN).first();
        await expect(disconnect).toBeVisible();
        await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.url().includes(`/users/${B_ID}/connect`) &&
                    r.request().method() === 'DELETE',
                { timeout: 10_000 }
            ),
            // Removing a connection asks first (bnConfirmDisconnect); confirm it.
            disconnect.click().then(() => page.getByRole('button', { name: 'Remove connection' }).click()),
        ]);
        expect(await connectionCount('accepted', A_ID, B_ID), 'disconnect must remove the accepted row').toBe(0);
        // EFFECT: the status and connections routes read the pair as not connected.
        expect(await connectionState(page, B_ID), 'connection/status after disconnect').toBe('none');
        expect(await relationIds(page, '/me/connections?per_page=50'), 'B left A\'s connections').not.toContain(B_ID);

        // Reload — Connect CTA is back.
        await page.reload();
        await expect(page.locator(HERO).first().locator(CONNECT_BTN).first()).toBeVisible();
    });

    test('J-704 block then unblock a member (DB + blocked-list confirm)', async ({ page }) => {
        await loginAs(page, A_LOGIN);
        await page.goto(memberUrl(B_LOGIN));
        await expect(page.locator(HERO).first()).toBeVisible();

        // Block via the kebab -> shared confirm dialog.
        const wrap = await openMoreMenu(page);
        const blockItem = wrap.locator(BLOCK_ITEM).first();
        await expect(blockItem).toBeVisible();
        await blockItem.click();
        await expect(page.locator(DIALOG)).toBeVisible();
        await Promise.all([
            page.waitForEvent('load'), // Blocking reloads the profile.
            page.waitForResponse(
                (r) =>
                    r.url().includes(`/users/${B_ID}/block`) &&
                    r.request().method() === 'POST',
                { timeout: 10_000 }
            ),
            page.locator(DIALOG_CONFIRM).click(),
        ]);
        expect(await blockTypeCount('block'), 'block must create a wp_bn_blocks row').toBe(1);
        // EFFECT: the blocked-list route names B.
        expect(await relationIds(page, '/me/blocked'), 'B is in A\'s blocked list per the route').toContain(B_ID);

        // A is site staff, who still open a profile they blocked; a member gets the
        // "You blocked X" page instead (PageRouter, blocked-member.php).
        await expect(page.locator(HERO).first()).toBeVisible();
        // The blocked member is now listed in Settings -> Privacy (server truth).
        await page.goto(SETTINGS_PRIVACY);
        const blockedRow = page.locator(
            `.bn-ep-relation[data-relation="block"][data-user-id="${B_ID}"]`
        );
        await expect(blockedRow).toBeVisible();

        // Unblock via the blocked-list row (relation-remove handler -> DELETE).
        await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.url().includes(`/users/${B_ID}/block`) &&
                    r.request().method() === 'DELETE',
                { timeout: 10_000 }
            ),
            blockedRow.locator('[data-bn-relation-remove]').first().click(),
        ]);
        expect(await blockTypeCount('block'), 'unblock must remove the wp_bn_blocks row').toBe(0);
        expect(await relationIds(page, '/me/blocked'), 'B left A\'s blocked list per the route').not.toContain(B_ID);

        // Reload — the row is gone from the blocked list.
        await page.goto(SETTINGS_PRIVACY);
        await expect(
            page.locator(`.bn-ep-relation[data-relation="block"][data-user-id="${B_ID}"]`)
        ).toHaveCount(0);
    });

    test('J-705 report a member; repeat is rejected as already-reported', async ({ page }) => {
        await loginAs(page, A_LOGIN);
        await page.goto(memberUrl(B_LOGIN));
        await expect(page.locator(HERO).first()).toBeVisible();

        // First report — default reason "spam".
        let wrap = await openMoreMenu(page);
        await wrap.locator(REPORT_ITEM).first().click();
        await expect(page.locator(DIALOG)).toBeVisible();
        await Promise.all([
            page.waitForResponse(
                (r) => r.url().includes('/reports') && r.request().method() === 'POST',
                { timeout: 10_000 }
            ),
            page.locator(DIALOG_CONFIRM).click(),
        ]);
        // Success closes the dialog and creates exactly one report row.
        await expect(page.locator(DIALOG)).toBeHidden();
        expect(await reportCount(), 'report must create a wp_bn_reports row').toBe(1);

        // The menu now says Reported instead of offering Report again, live and after a
        // reload (server render), so a member cannot file the same report twice.
        wrap = await openMoreMenu(page);
        await expect(wrap.locator(REPORT_ITEM).first()).toBeHidden();
        await expect(wrap.locator('[data-bn-reported]').first()).toBeVisible();
        await page.reload();
        wrap = await openMoreMenu(page);
        await expect(wrap.locator(REPORT_ITEM).first()).toBeHidden();
        await expect(wrap.locator('[data-bn-reported]').first()).toBeVisible();

        // Server truth: a repeat over REST is refused 409 already-reported and writes
        // no duplicate row.
        const second = await bnApi(page, 'POST', '/reports', { object_type: 'user', object_id: B_ID, reason: 'spam' });
        expect(second.status, 'second report must be rejected (409)').toBe(409);
        expect(await reportCount(), 'already-reported must NOT write a duplicate').toBe(1);
    });

    test('J-706 mute then unmute a member (reload label flip + DB confirm)', async ({ page }) => {
        await loginAs(page, A_LOGIN);
        await page.goto(memberUrl(B_LOGIN));
        await expect(page.locator(HERO).first()).toBeVisible();

        // Mute.
        let wrap = await openMoreMenu(page);
        const muteItem = wrap.locator(MUTE_ITEM).first();
        await expect(muteItem).toBeVisible();
        await expect(muteItem).toHaveText(/mute/i);
        await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.url().includes(`/users/${B_ID}/mute`) &&
                    r.request().method() === 'POST',
                { timeout: 10_000 }
            ),
            muteItem.click(),
        ]);
        expect(await blockTypeCount('mute'), 'mute must create a wp_bn_blocks(mute) row').toBe(1);
        // EFFECT: the muted-list route names B.
        expect(await relationIds(page, '/me/muted'), 'B is in A\'s muted list per the route').toContain(B_ID);

        // Reload — server truth now labels the control "Unmute".
        await page.reload();
        wrap = await openMoreMenu(page);
        const unmuteItem = wrap.locator(MUTE_ITEM).first();
        await expect(unmuteItem).toBeVisible();
        await expect(unmuteItem).toHaveText(/unmute/i);

        // Unmute.
        await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.url().includes(`/users/${B_ID}/mute`) &&
                    r.request().method() === 'DELETE',
                { timeout: 10_000 }
            ),
            unmuteItem.click(),
        ]);
        expect(await blockTypeCount('mute'), 'unmute must remove the wp_bn_blocks(mute) row').toBe(0);
        expect(await relationIds(page, '/me/muted'), 'B left A\'s muted list per the route').not.toContain(B_ID);
    });
});
