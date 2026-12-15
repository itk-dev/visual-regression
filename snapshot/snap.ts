import fs from 'node:fs';
import path from 'node:path';
import { expect, test, type Page, type PageScreenshotOptions } from '@playwright/test';
import { ANONYMOUS, assertValidName, PREVIOUS_DIR, SCREENSHOTS_DIR } from './config';

/** Options for snap(). */
export interface SnapOptions {
  /** Screenshot only this element instead of the page. */
  element?: string;
  /** Full scroll height (default) or only the visible viewport. */
  fullPage?: boolean;
  /** Selectors to paint over, e.g. dates and carousels. */
  mask?: string[];
}

/** What snap() records for results.mjs, as a "vr-shot" annotation. */
export interface ShotRecord {
  /** The image's file name, e.g. "editor--admin--desktop.png". */
  file: string;
  /** The name passed to snap(). */
  name: string;
  /** The pages.json user, or "anonymous". */
  user: string;
  /** The Playwright project, i.e. the viewport ("desktop" or "mobile"). */
  viewport: string;
  /** "added" without a previous image, otherwise "compared". */
  status: 'added' | 'compared';
  /** Playwright's error message when the comparison found a difference. */
  error?: string;
  /** Path of Playwright's diff image when the comparison found a difference. */
  diff?: string;
}

/**
 * Takes a screenshot once, saves it to screenshots/ and compares that same
 * image with the previous release's. A difference doesn't fail the test by itself:
 * results.mjs turns it into a "changed" shot.
 *
 * @param page - the page to screenshot
 * @param name - the image name; letters, digits, `_` and single dashes
 * @param options - an element, full page or viewport only, and masks
 * @throws Error if the name is invalid or used twice, or the element isn't found
 */
export async function snap(page: Page, name: string, options: SnapOptions = {}): Promise<void> {
  assertValidName(name, 'snapshot name');

  const testInfo = test.info();
  const user = testInfo.annotations.find((a) => a.type === 'vr-user')?.description ?? ANONYMOUS;
  const viewport = testInfo.project.name;
  const file = `${user === ANONYMOUS ? '' : `${user}--`}${name}--${viewport}.png`;

  await page.evaluate(() => document.fonts.ready.then(() => undefined));
  // Some pages never go fully idle (polling, live chat); screenshot them anyway.
  await page.waitForLoadState('networkidle', { timeout: 10_000 }).catch(() => undefined);

  const screenshotOptions: PageScreenshotOptions = {
    animations: 'disabled',
    caret: 'hide',
    scale: 'css',
    mask: (options.mask ?? []).map((selector) => page.locator(selector)),
  };
  let buffer: Buffer;
  if (options.element) {
    const element = page.locator(options.element).first();
    await element.waitFor({ timeout: 10_000 }).catch(() => {
      throw new Error(`Element "${options.element}" not found`);
    });
    buffer = await element.screenshot(screenshotOptions);
  } else {
    buffer = await page.screenshot({ ...screenshotOptions, fullPage: options.fullPage ?? true });
  }

  // Taken once: this exact image is both saved and compared.
  const target = path.join(SCREENSHOTS_DIR, file);
  fs.mkdirSync(SCREENSHOTS_DIR, { recursive: true });
  if (fs.existsSync(target)) {
    throw new Error(`Screenshot name "${file}" is used twice`);
  }
  fs.writeFileSync(target, buffer);

  const record: ShotRecord = { file, name, user, viewport, status: 'added' };

  // Checked here rather than left to Playwright, so a missing previous image
  // never depends on how Playwright treats missing snapshots.
  if (fs.existsSync(path.join(PREVIOUS_DIR, file))) {
    record.status = 'compared';
    const errorsBefore = testInfo.errors.length;
    const attachmentsBefore = testInfo.attachments.length;

    // Soft, so every screenshot is taken even when some differ.
    expect.soft(buffer).toMatchSnapshot(file);

    if (testInfo.errors.length > errorsBefore) {
      record.error = testInfo.errors[testInfo.errors.length - 1].message;
      record.diff = testInfo.attachments
        .slice(attachmentsBefore)
        .find((attachment) => attachment.name.endsWith('-diff.png'))?.path;
    }
  }

  testInfo.annotations.push({ type: 'vr-shot', description: JSON.stringify(record) });
}
