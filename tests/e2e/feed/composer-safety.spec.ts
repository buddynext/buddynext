import { test, expect } from '../_fixtures/auth.fixture';
import { freezeMotion, PROBE, withToken } from '../_fixtures/css';
import { deletePostRest, postIdOfCard, readRestNonce, revealComposerTool } from '../_fixtures/feed-wave1.helpers';
import { sel, urls } from '../_fixtures/selectors';
import { userId, wp } from '../_fixtures/wp';
import { solidPng } from '../_fixtures/solid-png';
import type { Page } from '@playwright/test';

/**
 * J-890-composer-never-posts-by-surprise.
 *
 * Covers: cap-post-text-links-images-video-and-polls, cap-keep-a-draft-in-the-composer-so-it-isn-t-lost
 * Roles: admin, member
 *
 * What Post sends is what the member sees: a photo that failed is never dropped in silence, a
 * draft brings back words and audience but no mode, and one broken tool does not take Post with
 * it. Every control shows the same focus ring to a keyboard.
 */
const submitted = (page: Page): string[] => {
    const sent: string[] = [];
    page.on('request', (r) => {
        if (r.method() === 'POST' && /\/buddynext\/v1\/posts\/?$/.test(new URL(r.url()).pathname)) sent.push(r.postData() ?? '');
    });
    return sent;
};
const stamp = (): string => Date.now().toString().slice(-6);

test.describe('feed / composer safety', () => {
    test.use({ serviceWorkers: 'block' }); // the faked answers have to pass through page.route()
    test('J-890 tabs and tools share one accent focus ring', async ({ authenticatedPage: page }) => {
        await page.goto(urls.feed, { waitUntil: 'load' });
        await freezeMotion(page);
        // No click first: WebKit stops showing focus rings for scripted focus once the pointer was used.
        await page.locator(sel.composerTextarea).first().focus();
        const rings = new Set<string>();
        for (const selector of ['.bn-composer-switch__tab', '.bn-composer__tool']) {
            const controls = page.locator(`${selector}:visible`);
            const n = await controls.count();
            expect(n, `${selector} on the page`).toBeGreaterThan(0);
            for (let i = 0; i < n; i++) {
                const c = controls.nth(i);
                if (await c.isDisabled()) continue;
                await page.keyboard.press('Tab'); // keyboard in use, so focus shows its ring
                await c.focus();
                const s = await c.evaluate((e) => {
                    const o = getComputedStyle(e);
                    return { focused: e.matches(':focus-visible'), width: o.outlineWidth, style: o.outlineStyle, offset: o.outlineOffset, color: o.outlineColor };
                });
                expect(s, `${selector} #${i}`).toMatchObject({ focused: true, width: '2px', style: 'solid', offset: '3px' });
                expect(await withToken(c, '--bn-accent', PROBE, 'outline-color'), `${selector} #${i} ring follows the accent`).toBe(PROBE);
                rings.add(s.color);
            }
        }
        expect([...rings], 'one ring colour across tabs and tools').toHaveLength(1);
    });

    test('J-890 a photo that failed to attach holds the post until it is removed', async ({ authenticatedPage: page }) => {
        await page.goto(urls.feed, { waitUntil: 'load' });
        const nonce = await readRestNonce(page);
        const pick = page.locator('.bn-composer__tools .bn-composer__tool[data-wp-on--click="actions.pickMedia"]').first();
        test.skip(!(await pick.isVisible()), 'The media engine is off on this site.');
        const sent = submitted(page);
        await page.route(/\/buddynext\/v1\/me\/media(\/|\?|$)/, (route) =>
            route.request().method() === 'POST'
                ? route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ code: 'upload_failed', message: 'Upload failed.', data: { status: 500 } }) })
                : route.continue()
        );
        const text = `Sunset from the roof, photo attached ${stamp()}`;
        try {
            await page.locator(sel.composerTextarea).first().fill(text);
            const [chooser] = await Promise.all([page.waitForEvent('filechooser'), pick.click()]);
            await chooser.setFiles({ ...solidPng(80, 60), name: 'roof.png' });
            const failed = page.locator('.bn-composer__media-failed');
            await expect(failed).toBeVisible({ timeout: 20_000 });
            await expect(failed).toContainText('roof.png');

            await page.locator(sel.composerSubmit).first().click();
            await expect(page.locator('.bn-composer__error-text').first()).toHaveText(/did not attach/);
            await expect(page.locator(sel.composerTextarea).first(), 'the words stay').toHaveValue(text);
            expect(sent, 'nothing was posted without the photo').toEqual([]);

            await failed.locator('.bn-composer__media-failed-remove').click();
            await expect(failed).toHaveCount(0);
            await page.locator(sel.composerSubmit).first().click();
            await expect(page.locator(sel.postCard).filter({ hasText: text }).first()).toBeVisible({ timeout: 10_000 });
            expect(sent).toHaveLength(1);
        } finally {
            await page.goto(urls.feed);
            await deletePostRest(page.request, nonce, await postIdOfCard(page, text));
        }
    });

    for (const mode of ['poll', 'schedule', 'announcement'] as const) {
        test(`J-890 a draft written in ${mode} mode comes back as words and audience only`, async ({ authenticatedPage: page }) => {
            // Drafts live on the server too: the previous mode's draft would open with its audience.
            const uid = await userId(process.env.BN_TEST_USER ?? 'varundubey');
            await wp(['user', 'meta', 'delete', String(uid), 'bn_composer_draft']).catch(() => undefined); // none stored: wp exits 1
            await page.goto(urls.feed, { waitUntil: 'load' });
            const composer = page.locator(sel.composer).first();
            const panel = { poll: '.bn-composer__poll-options', schedule: '.bn-composer__schedule:not(.bn-composer__announce)', announcement: '.bn-composer__announce' }[mode];
            const action = { poll: 'togglePoll', schedule: 'toggleSchedule', announcement: 'toggleAnnouncement' }[mode];
            const tool = composer.locator(`.bn-composer__tool[data-wp-on--click="actions.${action}"]`).first();
            test.skip((await tool.count()) === 0, `The ${mode} tool is off on this site.`);

            const chip = composer.locator('.bn-composer__privacy-chip');
            const audienceBefore = (await chip.innerText()).trim();
            await chip.click();
            await composer.locator('[data-wp-on--click="actions.setPrivacy"]:visible').filter({ hasText: /only me/i }).first().click();
            const audience = (await chip.innerText()).trim();
            expect(audience).not.toBe(audienceBefore);

            await revealComposerTool(page, tool);
            await tool.click();
            await expect(composer.locator(panel)).toBeVisible();
            const text = `Thinking about which weekend works best ${stamp()}`;
            await composer.locator(sel.composerTextarea).fill(text);
            const draft = () => page.evaluate((t) => Object.entries(localStorage).find(([k, v]) => k.startsWith('bn_composer_draft_') && v.includes(t)) ?? null, text);
            await expect.poll(draft, { message: 'draft saved' }).not.toBeNull();

            // Drafts stored before this rule carried the mode. One of those must heal, not reopen it.
            const [key, value] = (await draft())!;
            await page.evaluate(
                ([k, v]) => localStorage.setItem(k, v),
                [key, JSON.stringify({ ...JSON.parse(value), composerType: mode === 'schedule' ? 'text' : mode, scheduleOpen: mode === 'schedule', scheduledAt: mode === 'schedule' ? '2099-01-01 10:00:00' : '' })]
            );
            await page.reload({ waitUntil: 'load' });
            await expect(composer.locator(sel.composerTextarea)).toHaveValue(text);
            await expect.poll(async () => (await chip.innerText()).trim(), { message: 'audience restored' }).toBe(audience);
            for (const p of ['.bn-composer__poll-options', '.bn-composer__schedule:not(.bn-composer__announce)', '.bn-composer__announce']) {
                if (await composer.locator(p).count()) await expect(composer.locator(p), `${p} stays closed`).toBeHidden();
            }
            await expect(page.locator(sel.composerSubmit).first()).toBeEnabled();
        });
    }

    test('J-890 a tool that breaks does not take Post with it', async ({ authenticatedPage: page }) => {
        // Give the announcement tool a date it cannot read, before the page's scripts start.
        await page.addInitScript(() => {
            document.addEventListener('readystatechange', () => {
                const el = document.querySelector('.bn-composer[data-wp-context]');
                if (document.readyState !== 'interactive' || !el) return;
                const ctx = JSON.parse(el.getAttribute('data-wp-context') ?? '{}');
                el.setAttribute('data-wp-context', JSON.stringify({ ...ctx, announcementExpiresAt: 5 }));
            });
        });
        await page.goto(urls.feed, { waitUntil: 'load' });
        const nonce = await readRestNonce(page);
        const sent = submitted(page);
        const text = `Spare ticket for Friday if anyone wants it ${stamp()}`;
        try {
            const seeded = await page.locator(sel.composer).first().evaluate((el) => JSON.parse(el.getAttribute('data-wp-context') ?? '{}').announcementExpiresAt);
            expect(seeded, 'the broken value reached the composer').toBe(5);
            await page.locator(sel.composerTextarea).first().fill(text);
            await page.locator(sel.composerSubmit).first().click();
            await expect(page.locator(sel.postCard).filter({ hasText: text }).first()).toBeVisible({ timeout: 10_000 });
            expect(sent).toHaveLength(1);
        } finally {
            await page.goto(urls.feed);
            await deletePostRest(page.request, nonce, await postIdOfCard(page, text));
        }
    });
});
