import { test, expect } from '../_fixtures/auth.fixture';
import { freezeMotion, PROBE, withToken } from '../_fixtures/css';

/**
 * J-881-admin-shared-controls.
 *
 * Covers: cap-edit-the-emails-it-sends
 * Roles: admin
 *
 * Four shared admin styles owners meet on every screen: a sortable column heading reads as a
 * heading, a textarea keeps the height its handle sets, a field's edge is the 3:1 control
 * colour, and the email editor shows no empty card above Plain text and Preview.
 */
const admin = (query: string): string => `/wp-admin/admin.php?page=${query}`;

test.describe('admin / shared controls', () => {
    test('J-881 sort links read as their column heading, whatever the ink', async ({ authenticatedPage: page }) => {
        await page.goto(admin('buddynext-members'), { waitUntil: 'domcontentloaded' });
        await freezeMotion(page);
        const links = page.locator('table.bn-table th a.bn-th-sort:not(.is-active)');
        expect(await links.count(), 'the Members list has sortable headings').toBeGreaterThan(0);

        // Admin has no dark palette of its own, so "dark" here is the heading ink changing: the
        // link has to follow it, which a fixed link blue cannot do.
        for (const ink of ['', 'rgb(240, 240, 240)']) {
            const seen = await links.evaluateAll((els, colour) => {
                return els.map((a) => {
                    const th = a.closest('th')!;
                    if (colour) (th as HTMLElement).style.setProperty('color', colour, 'important');
                    const l = getComputedStyle(a);
                    const h = getComputedStyle(th);
                    return { link: l.color, heading: h.color, line: l.textDecorationLine, sameType: l.fontSize === h.fontSize && l.fontWeight === h.fontWeight };
                });
            }, ink);
            for (const s of seen) {
                expect(s.link, 'sort link colour vs its heading').toBe(s.heading);
                expect(s.line, 'no underline at rest').toBe('none');
                expect(s.sameType, 'same size and weight as the heading').toBe(true);
            }
        }
    });

    test('J-881 an admin textarea keeps the height its resize handle sets', async ({ authenticatedPage: page }) => {
        let checked = 0;
        for (const query of ['buddynext-settings&tab=registration', 'buddynext-notifications&tab=templates']) {
            await page.goto(admin(query), { waitUntil: 'domcontentloaded' });
            await freezeMotion(page);
            const seen = await page.locator('textarea').evaluateAll((els) =>
                (els as HTMLTextAreaElement[])
                    .filter((t) => t.offsetParent !== null && !t.readOnly)
                    .map((t) => {
                        const want = Math.round(t.getBoundingClientRect().height) + 120;
                        t.style.height = `${want}px`; // what dragging the handle writes
                        return { id: t.id || t.name, want, got: Math.round(t.getBoundingClientRect().height), resize: getComputedStyle(t).resize };
                    })
            );
            for (const t of seen) {
                checked++;
                expect(t.resize, `${t.id}: has a handle`).not.toBe('none');
                expect(Math.abs(t.got - t.want), `${t.id}: wanted ${t.want}px, got ${t.got}px`).toBeLessThanOrEqual(1);
            }
        }
        expect(checked, 'visible textareas were measured').toBeGreaterThan(0);
    });

    test('J-881 admin fields draw their edge with the control colour', async ({ authenticatedPage: page }) => {
        await page.goto(admin('buddynext-settings&tab=registration'), { waitUntil: 'domcontentloaded' });
        await freezeMotion(page);
        const main = page.locator('.bn-admin-hub');
        for (const [name, field] of [
            ['text input', main.locator('input[type="text"]:visible, input[type="number"]:visible').first()],
            ['select', main.locator('select:visible').first()],
            ['textarea', main.locator('textarea:visible').first()],
        ] as const) {
            if (!(await field.count())) continue;
            expect(await withToken(field, '--bn-line-control', PROBE, 'border-top-color'), `${name} edge`).toBe(PROBE);
        }
        expect(await main.locator('input[type="text"]:visible, input[type="number"]:visible').count(), 'a text field was checked').toBeGreaterThan(0);
    });

    test('J-881 the email editor hides its save form with its panel', async ({ authenticatedPage: page }) => {
        await page.goto(admin('buddynext-notifications&tab=templates'), { waitUntil: 'domcontentloaded' });
        const form = page.locator('#bn-email-save-form');
        const tabs = page.locator('.bn-email-editor [role="tab"], [role="tab"][aria-controls^="bn-email-panel"]');
        const panels = await tabs.evaluateAll((els) => els.map((e) => e.getAttribute('aria-controls') ?? ''));
        expect(panels.length, 'HTML, Plain and Preview tabs').toBe(3);
        for (let i = 0; i < panels.length; i++) {
            await tabs.nth(i).click();
            await expect(page.locator(`#${panels[i]}`)).toBeVisible();
            const holdsPanel = (await form.locator(`#${panels[i]}`).count()) > 0;
            if (holdsPanel) await expect(form, `${panels[i]}: the form shows its own panel`).toBeVisible();
            else expect(await form.boundingBox(), `${panels[i]}: no empty card above the panel`).toBeNull();
        }
        // Back on the HTML tab the form returns, so nothing became unsavable.
        await tabs.first().click();
        await expect(form).toBeVisible();
    });
});
