import { test, expect } from '../_fixtures/auth.fixture';
import { urls } from '../_fixtures/selectors';

/**
 * J-128-notification-poll-follows-realtime.
 *
 * Unread-count polling and the Pro realtime events (card 10553075102).
 *
 * Roles: member
 *
 * Pro Realtime emits `bn:realtime:connection` ({ state }) and
 * `bn:realtime:notification-new` on document (Pro assets/js/realtime/store.js).
 * The events are dispatched here by hand, so the journey runs on a site without
 * a realtime server: it proves Free's side of the contract, not the socket.
 * The poll's next delay is read by recording what it hands to setTimeout.
 */
test.describe('notifications / realtime poll cadence', () => {
    test('poll slows while realtime is connected and returns when it drops', async ({ authenticatedPage: page }) => {
        await page.goto(urls.feed);
        await page.waitForFunction(() => (window as any).__bnNotifPollInstalled === true);

        const result = await page.evaluate(async () => {
            const delays: number[] = [];
            const realTimeout = window.setTimeout;
            (window as any).setTimeout = (fn: () => void, ms?: number) => {
                if ((ms ?? 0) >= 1000) {
                    delays.push(ms as number);
                }
                return realTimeout(fn, ms);
            };
            const last = () => delays[delays.length - 1];
            const fire = (name: string, detail: object) => document.dispatchEvent(new CustomEvent(name, { detail }));
            // The notification count only: the messages bubble reads its own /messages/unread-count on load.
            const polls = () => performance.getEntriesByType('resource').filter((e) => e.name.includes('/notifications/unread-count')).length;
            const settle = () => new Promise((r) => realTimeout(r, 1500));

            const out: Record<string, number> = {};
            document.body.click();
            out.withoutRealtime = last();
            fire('bn:realtime:connection', { state: 'connected' });
            out.connected = last();
            const timers = delays.length;
            document.body.click();
            out.timersArmedByClickWhileLive = delays.length - timers;
            const before = polls();
            fire('bn:realtime:notification-new', {});
            await settle();
            out.pollsOnNotification = polls() - before;
            fire('bn:realtime:connection', { state: 'unavailable' });
            out.afterDisconnect = last();
            (window as any).setTimeout = realTimeout;
            return out;
        });

        expect(result.withoutRealtime, 'without realtime a click arms the 5 s hot poll').toBe(5000);
        expect(result.connected, 'connected: the next poll is two minutes away').toBe(120000);
        expect(result.timersArmedByClickWhileLive, 'connected: a click does not re-arm a hot poll').toBe(0);
        expect(result.pollsOnNotification, 'a realtime notification re-reads the count at once').toBe(1);
        expect([5000, 30000], 'disconnected: back to the normal cadence').toContain(result.afterDisconnect);
    });
});
