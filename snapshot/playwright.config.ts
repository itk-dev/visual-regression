import fs from 'node:fs';
import path from 'node:path';
import { defineConfig } from '@playwright/test';

// Changing anything here that affects rendering or comparison makes new
// screenshots differ from those of earlier releases. results.mjs records the
// Playwright version and threshold, so such comparisons are flagged.

/** Per-pixel colour threshold from package.json; also recorded in manifest.json by results.mjs. */
const { threshold } = JSON.parse(fs.readFileSync(path.join(__dirname, 'package.json'), 'utf8')).visualRegression;

/** The specs that take screenshots: the generic pages.json spec and the project's own. */
const shots = ['pages.spec.ts', 'project/**/*.spec.ts'];

/**
 * The Playwright config: a setup project that logs in the pages.json users,
 * then every spec at two viewports, desktop and mobile.
 */
export default defineConfig({
  testDir: '.',
  outputDir: 'test-results',
  // toMatchSnapshot() compares against the previous release's screenshots.
  snapshotPathTemplate: '{testDir}/previous/{arg}{ext}',
  updateSnapshots: 'none',
  fullyParallel: true,
  forbidOnly: true,
  retries: 0,
  reporter: [['list'], ['json', { outputFile: 'report.json' }]],
  expect: {
    toMatchSnapshot: { threshold },
  },
  use: {
    baseURL: process.env.BASE_URL,
    browserName: 'chromium',
    locale: 'da-DK',
    timezoneId: 'Europe/Copenhagen',
  },
  projects: [
    { name: 'setup', testMatch: 'auth.setup.ts' },
    {
      name: 'desktop',
      testMatch: shots,
      dependencies: ['setup'],
      use: { viewport: { width: 1280, height: 800 }, deviceScaleFactor: 1 },
    },
    {
      name: 'mobile',
      testMatch: shots,
      dependencies: ['setup'],
      use: { viewport: { width: 375, height: 667 }, deviceScaleFactor: 1, isMobile: true, hasTouch: true },
    },
  ],
});
