import fs from 'node:fs';
import { test as setup } from '@playwright/test';
import { ANONYMOUS, AUTH_DIR, authFile, loadConfig } from './config';

// Logs in each user from pages.json once per run and saves the session,
// which every viewport then reuses.

/** The login form and the users to log in, from pages.json. */
const { login, users } = loadConfig();

for (const { user, username, password } of users) {
  if (user === ANONYMOUS) {
    continue;
  }

  /**
   * Fills in the login form as the user and saves the session.
   *
   * @param fixtures - the page to log in with
   * @throws Error "login failed for <user>" if login.loggedIn doesn't appear
   */
  setup(`login ${user}`, async ({ page }) => {
    await page.goto(login.path);
    await page.locator(login.username).fill(username ?? user);
    await page.locator(login.password).fill(password ?? '');
    await page.locator(login.submit).click();

    try {
      await page.locator(login.loggedIn).first().waitFor({ timeout: 15_000 });
    } catch {
      // Without this check the login page would be screenshotted as a visual change.
      throw new Error(`login failed for ${user}`);
    }

    fs.mkdirSync(AUTH_DIR, { recursive: true });
    await page.context().storageState({ path: authFile(user) });
  });
}
