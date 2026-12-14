import { test } from './test';
import { snap } from './snap';
import { loadConfig } from './config';

// One test per page in the project's pages.json, per user.

for (const group of loadConfig().users) {
  test.describe(group.user, () => {
    test.use({ vrUser: group.user });

    for (const entry of group.pages) {
      /**
       * Opens the page as the group's user and takes its screenshot.
       *
       * @param fixtures - the page, logged in as the group's user
       * @throws Error if the page doesn't answer 2xx or a selector isn't found
       */
      test(entry.name, async ({ page }) => {
        const response = await page.goto(entry.path);
        if (response && !response.ok()) {
          throw new Error(`${entry.path} answered ${response.status()}`);
        }
        if (entry.waitFor) {
          await page.locator(entry.waitFor).first().waitFor();
        }
        await snap(page, entry.name, { element: entry.selector ?? undefined, fullPage: entry.fullPage, mask: entry.mask });
      });
    }
  });
}
