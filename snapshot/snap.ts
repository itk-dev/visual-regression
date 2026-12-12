import fs from 'node:fs';
import path from 'node:path';
import { expect, test, type Page, type PageScreenshotOptions } from '@playwright/test';
import { ANONYMOUS, assertValidName, BASELINE_DIR, SCREENSHOTS_DIR } from './config';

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
  file: string;
  name: string;
  user: string;
  viewport: string;
  status: 'added' | 'compared';
  error?: string;
  diff?: string;
}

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

  // Checked here rather than left to Playwright, so a missing baseline image
  // never depends on how Playwright treats missing snapshots.
  if (fs.existsSync(path.join(BASELINE_DIR, file))) {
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
