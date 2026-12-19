import { test, expect, request as apiRequest, type Browser } from '@playwright/test';
import { dbExec, ensureUser, settleOverlays, snapshotOption, tablePrefix, userId, wp } from '../_fixtures/wp';

/**
 * J-886-social-login-cookie-and-session.
 *
 * Covers: cap-register-and-log-in-without-wp-login
 * Roles: anon, member
 *
 * The browser-binding cookie stays SameSite=Lax for every provider that returns by GET; only
 * Apple, which returns by cross-site POST, gets None, and only with Secure. And the social door
 * has the same locks as the password door: a member held for approval, or one with two-step
 * sign-in, does not get a session from it.
 *
 * No provider is contacted. The start route is read without following its redirect, with made-up
 * credentials; the session half runs against the dev site's mock provider (bn-mock-oauth-provider).
 */
const LOGIN = 'bn_e2e_social';
const MOCK_EMAIL = 'mockmember@example.test'; // the one identity the mock provider asserts

test.describe('auth / social sign-in', () => {
    // SocialLogin allows 12 hits a minute per address; these runs are hits of their own.
    test.beforeEach(async () => {
        const p = await tablePrefix();
        await dbExec(`DELETE FROM ${p}bn_rate_limits WHERE rl_key LIKE 'bn_oauth_rl_%'`);
    });

    test('J-886 the state cookie is Lax for GET providers, None and Secure only for Apple', async ({ baseURL }) => {
        const option = await snapshotOption('buddynext_social_login');
        const real = await wp(['eval', `$n = 0; foreach ( (array) get_option( 'buddynext_social_login' ) as $id => $p ) { if ( 'mockoauth' !== $id && ( ! empty( $p['client_secret'] ) || ! empty( $p['private_key'] ) ) ) { ++$n; } } echo 'REAL:' . $n;`]);
        test.skip(!real.includes('REAL:0'), 'Real provider credentials are stored here; they are not swapped out.');
        const https = (baseURL ?? '').replace(/^http:/, 'https:');
        const api = await apiRequest.newContext({ ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
        const start = async (origin: string, provider: string) => {
            const res = await api.get(`${origin}/oauth/${provider}/`, { maxRedirects: 0 });
            const cookie = res.headersArray().filter((h) => h.name.toLowerCase() === 'set-cookie' && h.value.startsWith('bn_oauth_state=')).pop()?.value ?? '';
            return { status: res.status(), to: res.headers()['location'] ?? '', cookie };
        };
        try {
            await wp([
                'eval',
                `$o = (array) get_option( 'buddynext_social_login' ); unset( $o['mockoauth'] ); foreach ( array( 'google', 'github' ) as $id ) { $o[ $id ] = array( 'enabled' => true, 'client_id' => 'bn-e2e', 'client_secret' => 'bn-e2e' ); }` +
                    ` $o['apple'] = array( 'enabled' => true, 'client_id' => 'bn.e2e', 'team_id' => 'E2E', 'key_id' => 'E2E', 'private_key' => 'bn-e2e' ); update_option( 'buddynext_social_login', $o );`,
            ]);
            for (const [id, host] of [['google', 'accounts.google.com'], ['github', 'github.com']]) {
                const r = await start(https, id);
                expect(r.status, id).toBe(302);
                expect(new URL(r.to).hostname, `${id} sends the visitor to the provider`).toBe(host);
                expect(r.cookie, id).toMatch(/;\s*SameSite=Lax/i);
                expect(r.cookie, id).toMatch(/;\s*HttpOnly/i);
            }
            const apple = await start(https, 'apple');
            expect(apple.status).toBe(302);
            expect(new URL(apple.to).hostname).toBe('appleid.apple.com');
            expect(new URL(apple.to).searchParams.get('response_mode'), 'Apple returns by POST').toBe('form_post');
            expect(apple.cookie).toMatch(/;\s*SameSite=None/i);
            expect(apple.cookie, 'None without Secure is dropped by every browser').toMatch(/;\s*Secure/i);
            expect(apple.cookie).toMatch(/;\s*HttpOnly/i);
            if ((baseURL ?? '').startsWith('http:')) {
                // On plain HTTP that cookie cannot exist, so Apple is refused rather than broken later.
                const plain = await start(baseURL!, 'apple');
                expect(plain.to).toContain('bn_social_error=unavailable');
                expect(plain.cookie).toBe('');
            }
        } finally {
            expect(await option.restore(), 'buddynext_social_login restored byte for byte').toBe(true);
            await api.dispose();
        }
    });

    /** Walk the mock provider's whole round trip in a clean browser. */
    const signIn = async (browser: Browser, baseURL: string | undefined) => {
        const ctx = await browser.newContext({ baseURL });
        const page = await ctx.newPage();
        await settleOverlays(page);
        await page.goto('/oauth/mockoauth/', { waitUntil: 'domcontentloaded', timeout: 60_000 }); // four hops, two of them the site calling itself
        const session = (await ctx.cookies()).some((c) => c.name.startsWith('wordpress_logged_in'));
        return { ctx, page, session };
    };

    test('J-886 a held or two-step member gets no session from the social door', async ({ browser, baseURL }) => {
        test.setTimeout(180_000);
        const mock = (await wp(['eval', `echo 'READY:' . implode( ',', array_column( \\BuddyNext\\Auth\\SocialLogin::ready_providers(), 'id' ) );`])).includes('mockoauth');
        test.skip(!mock, 'Needs the dev site mock provider (mu-plugin bn-mock-oauth-provider.php).');
        const owner = (await wp(['eval', `$u = get_user_by( 'email', '${MOCK_EMAIL}' ); echo 'OWNER:' . ( $u ? $u->user_login : '' );`])).split('OWNER:')[1].trim();
        test.skip(owner !== '' && owner !== LOGIN, 'The mock identity already belongs to a member of this site.');
        const id = await ensureUser(LOGIN, MOCK_EMAIL, 'Nora Lindqvist');
        try {
            // Control: with no lock on the account this very walk signs the member in.
            const open = await signIn(browser, baseURL);
            expect(open.session, 'an ordinary member is signed in').toBe(true);
            await open.ctx.close();

            await wp(['user', 'meta', 'update', String(id), 'bn_pending_approval', '1']);
            const held = await signIn(browser, baseURL);
            expect(held.session, 'a held member has no session').toBe(false);
            expect(new URL(held.page.url()).searchParams.get('bn_social_error'), 'and is told why').toBeTruthy();
            await expect(held.page.getByRole('alert').filter({ hasText: /approv/i }).first()).toBeVisible();
            await held.ctx.close();
            await wp(['user', 'meta', 'delete', String(id), 'bn_pending_approval']);

            await wp(['eval', `update_user_meta( ${id}, 'bn_2fa_enabled', '1' ); update_user_meta( ${id}, 'bn_2fa_secret', 'JBSWY3DPEHPK3PXP' );`]);
            const twoStep = await signIn(browser, baseURL);
            expect(twoStep.session, 'a two-step member has no session yet').toBe(false);
            expect(new URL(twoStep.page.url()).searchParams.get('bn_2fa'), 'and carries a ticket to the code step').toBeTruthy();
            await expect(twoStep.page.locator('input[autocomplete="one-time-code"]').first()).toBeVisible();
            const me = await twoStep.ctx.request.get('/wp-json/buddynext/v1/me/profile');
            expect([401, 403], 'the API agrees').toContain(me.status());
            await twoStep.ctx.close();
        } finally {
            await wp(['user', 'delete', String(await userId(LOGIN)), '--yes']).catch(() => undefined);
        }
    });
});
