import fs from 'node:fs';
import { test as base } from '@playwright/test';
import { ANONYMOUS, authFile } from './config';

export { expect } from '@playwright/test';

/**
 * Playwright's test with a vrUser option. A logged-in user runs with the
 * session auth.setup.ts saved for it, in its own browser context.
 *
 * @example
 * test.use({ vrUser: 'editor' }); // a user from pages.json
 */
export const test = base.extend<{ vrUser: string; vrUserAnnotation: void }>({
  /** The pages.json user to run as; anonymous by default. */
  vrUser: [ANONYMOUS, { option: true }],

  /**
   * Loads the vrUser's saved session into the browser context.
   *
   * @param fixtures - vrUser, and Playwright's own storageState for anonymous
   * @param use - hands the storage state to the test
   * @throws Error if the user has no saved session (not in pages.json)
   */
  storageState: async ({ vrUser, storageState }, use) => {
    if (vrUser === ANONYMOUS) {
      await use(storageState);
      return;
    }
    const file = authFile(vrUser);
    if (!fs.existsSync(file)) {
      throw new Error(`No session for user "${vrUser}": add it with a password to "users" in pages.json`);
    }
    await use(file);
  },

  /**
   * Records the vrUser as a "vr-user" annotation, which snap() reads to
   * prefix file names. Runs automatically for every test.
   *
   * @param fixtures - vrUser
   * @param use - runs the test
   * @param testInfo - the test the annotation is added to
   */
  vrUserAnnotation: [
    async ({ vrUser }, use, testInfo) => {
      testInfo.annotations.push({ type: 'vr-user', description: vrUser });
      await use();
    },
    { auto: true },
  ],
});
