import fs from 'node:fs';
import { test as base } from '@playwright/test';
import { ANONYMOUS, authFile } from './config';

export { expect } from '@playwright/test';

// Playwright's test with a vrUser option. A logged-in user runs with the
// session auth.setup.ts saved for it, in its own browser context.
export const test = base.extend<{ vrUser: string; vrUserAnnotation: void }>({
  vrUser: [ANONYMOUS, { option: true }],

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

  // snap() reads the user from this annotation to prefix file names.
  vrUserAnnotation: [
    async ({ vrUser }, use, testInfo) => {
      testInfo.annotations.push({ type: 'vr-user', description: vrUser });
      await use();
    },
    { auto: true },
  ],
});
