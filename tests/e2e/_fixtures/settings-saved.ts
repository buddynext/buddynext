import type { Page } from '@playwright/test';

/** The page wp-admin shows after a settings save. Not its address: wp-admin drops ?settings-updated from it at once. */
export const settingsSaved = (page: Page) =>
    page.waitForResponse((r) => r.request().redirectedFrom()?.url().includes('/options.php') ?? false, { timeout: 15_000 });
