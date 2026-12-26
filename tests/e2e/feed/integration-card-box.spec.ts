import { test, expect } from '../_fixtures/auth.fixture';
import { PROBE, withToken } from '../_fixtures/css';
import { solidPng } from '../_fixtures/solid-png';
import { ensureUser, userId, wp } from '../_fixtures/wp';
import type { Page } from '@playwright/test';

/**
 * J-891-integration-card-is-one-link.
 *
 * Covers: cap-integrate-with-wbcom-plugins
 * Roles: member
 *
 * A blog post or badge shared to the feed is one box: a tall cover never takes over the feed,
 * a click anywhere opens it, a keyboard sees one ring around the box, and badge art of any
 * shape fills its round plate.
 */
const AUTHOR = 'bn_e2e_cards';
const ART = 'https://e2e-art.invalid';

test.describe('feed / integration card', () => {
    test.use({ serviceWorkers: 'block' }); // the faked answers have to pass through page.route()
    const ids: Record<string, number> = {};

    test.beforeAll(async () => {
        const uid = await ensureUser(AUTHOR, `${AUTHOR}@example.com`, 'Amara Osei');
        for (const type of ['article', 'badge']) {
            const out = await wp([
                'eval',
                `$r = \\BuddyNext\\Feed\\IntegrationActivity::publish( ${uid}, '', home_url( '/?bn-e2e-card=${type}' ), 'Restoring a 1960s rowing boat', '${type}', 'Three winters of sanding, told honestly.', 0, array( 'image' => '${ART}/${type}.png', 'notify_space' => false ) ); echo 'CARD:' . ( is_wp_error( $r ) ? $r->get_error_code() : (int) $r );`,
            ]);
            ids[type] = Number(out.match(/CARD:(\d+)/)?.[1] ?? 0);
            expect(ids[type], `${type} card: ${out.slice(-120)}`).toBeGreaterThan(0);
        }
    });
    test.afterAll(async () => {
        for (const id of Object.values(ids)) {
            await wp(['eval', `( new \\BuddyNext\\Feed\\PostService() )->delete( ${id}, 1 );`]).catch(() => undefined);
        }
        const uid = await userId(AUTHOR);
        if (uid > 0) await wp(['user', 'delete', String(uid), '--yes']).catch(() => undefined);
    });

    const open = async (page: Page, type: 'article' | 'badge') => {
        // A portrait cover and a wide badge: the shapes that used to break the box.
        const art = type === 'article' ? solidPng(900, 1600) : solidPng(1600, 400);
        await page.route(`${ART}/**`, (route) => route.fulfill({ contentType: 'image/png', body: art.buffer }));
        await page.goto(`/p/${ids[type]}/`, { waitUntil: 'load' });
        const card = page.locator(type === 'article' ? '.bn-article-card[data-variant="cover"]' : '.bn-post-card__bridge-card--badge').first();
        const link = card.locator(type === 'article' ? '.bn-article-card__title a' : 'a.bn-post-card__bridge-title');
        await expect(card).toBeVisible();
        const img = card.locator('img').first();
        await expect.poll(() => img.evaluate((i: HTMLImageElement) => i.naturalWidth)).toBeGreaterThan(0);
        return { card, link, img };
    };

    for (const type of ['article', 'badge'] as const) {
        test(`J-891 the ${type} card crops its picture and shows one focus ring`, async ({ authenticatedPage: page }) => {
            const { card, link, img } = await open(page, type);

            const shape = await img.evaluate((i) => {
                const plate = i.parentElement!;
                return { fit: getComputedStyle(i).objectFit, clip: getComputedStyle(plate).overflowX, w: i.clientWidth, h: i.clientHeight, plateW: plate.clientWidth, plateH: plate.clientHeight };
            });
            expect(shape.fit, 'cropped, not letterboxed or stretched').toBe('cover');
            const size = `picture ${shape.w}x${shape.h} covers its slot ${shape.plateW}x${shape.plateH}`;
            expect(shape.w, size).toBeGreaterThanOrEqual(shape.plateW - 1);
            expect(shape.h, size).toBeGreaterThanOrEqual(shape.plateH - 1);
            expect(shape.clip, 'and nothing of it shows outside').toBe('hidden');
            if (type === 'article') {
                // Wide enough that 16:9 alone would pass 360px.
                await card.evaluate((c: HTMLElement) => { c.style.width = '900px'; c.style.maxWidth = 'none'; });
                const h = (await card.locator('.bn-article-card__media').boundingBox())!.height;
                expect(h, 'cover height in a wide feed').toBeGreaterThan(100);
                expect(h, 'cover height in a wide feed').toBeLessThanOrEqual(360);
                await card.evaluate((c: HTMLElement) => c.removeAttribute('style'));
            } else {
                expect(Math.abs(shape.plateW - shape.plateH), 'the plate is round, not oval').toBeLessThanOrEqual(1);
            }

            await page.keyboard.press('Tab');
            await link.focus();
            const ring = await card.evaluate((c) => ({ w: getComputedStyle(c).outlineWidth, s: getComputedStyle(c).outlineStyle }));
            expect(ring, 'ring around the box').toEqual({ w: '2px', s: 'solid' });
            expect(await withToken(card, '--bn-accent', PROBE, 'outline-color'), 'ring is the accent').toBe(PROBE);
            expect(await link.evaluate((a) => getComputedStyle(a).outlineStyle), 'and no second ring on the title').toBe('none');
        });

        test(`J-891 the whole ${type} box is one link`, async ({ authenticatedPage: page }) => {
            const { card } = await open(page, type);
            // Every part of the box that is not its own button reaches the same link.
            const missed = await card.evaluate((c, sel) => {
                const a = c.querySelector(sel)!;
                c.scrollIntoView({ block: 'center' });
                const r = c.getBoundingClientRect();
                const out: string[] = [];
                for (const fx of [0.04, 0.3, 0.6, 0.96]) {
                    for (const fy of [0.08, 0.4, 0.7, 0.92]) {
                        const hit = document.elementFromPoint(r.left + r.width * fx, r.top + r.height * fy);
                        // The picture is a second, unannounced link to the same page.
                        if (hit && !a.contains(hit) && hit.closest('a')?.getAttribute('href') !== a.getAttribute('href') && !hit.closest('button, .bn-post-card__bridge-actions, .bn-post-card__bridge-facts')) out.push(`${fx},${fy}: ${hit.className || hit.tagName}`);
                    }
                }
                return out;
            }, type === 'article' ? '.bn-article-card__title a' : 'a.bn-post-card__bridge-title');
            expect(missed, 'points of the box that are not the link').toEqual([]);
        });
    }
});
