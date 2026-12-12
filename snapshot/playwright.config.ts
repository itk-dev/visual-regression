import fs from 'node:fs';
import path from 'node:path';
import { defineConfig } from '@playwright/test';

// Changing anything here that affects rendering or comparison is a major
// version: baseline and release branch must be screenshotted the same way.

// Per-pixel colour threshold; also recorded in manifest.json by results.mjs.
const { threshold } = JSON.parse(fs.readFileSync(path.join(__dirname, 'package.json'), 'utf8')).visualRegression;

const shots = ['pages.spec.ts', 'project/**/*.spec.ts'];

export default defineConfig({
  testDir: '.',
  outputDir: 'test-results',
  // toMatchSnapshot() compares against the unpacked baseline zip.
  snapshotPathTemplate: '{testDir}/baseline/{arg}{ext}',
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
