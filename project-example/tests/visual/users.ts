import path from 'node:path';
import type { Page } from '@playwright/test';

/** One page to screenshot. */
export type VisualPage = {
  /** Part of the file name: letters, digits, _ and single dashes. Unique per user. */
  name: string;
  /** URL path, starting with "/". */
  path: string;
  /** Screenshot only this element (the first match); leave out for the whole page. */
  selector?: string;
  /** Selectors to paint over: things that change on every run, like dates. */
  mask?: string[];
  /** The expected HTTP status, for pages that aren't 2xx on purpose (e.g. 404). */
  status?: number;
  /** Runs after the page has loaded, before the screenshot, e.g. to open a menu. */
  prepare?: (page: Page) => Promise<void>;
};

/** A user and the pages screenshotted as that user. */
export type VisualUser = {
  /** Login name, and the prefix of the user's file names. "anonymous" isn't logged in. */
  user: string;
  /** The fixture password; leave out for anonymous. */
  password?: string;
  pages: VisualPage[];
};

/**
 * The pages to screenshot, per user, each at every viewport.
 *
 * @example
 * [
 *   {
 *     user: 'anonymous',
 *     pages: [
 *       { name: 'frontpage', path: '/' },
 *       // Only the main content, so a header change doesn't show on every page.
 *       { name: 'news', path: '/news', selector: 'main' },
 *       { name: 'header', path: '/', selector: 'header' },
 *       { name: 'events', path: '/events', selector: 'main', mask: ['time', '.date'] },
 *       { name: 'not-found', path: '/does-not-exist', status: 404 },
 *       {
 *         name: 'language-menu',
 *         path: '/',
 *         selector: 'header',
 *         prepare: async (page) => {
 *           await page.getByRole('button', { name: 'Sprog' }).click();
 *           await page.getByRole('menu').waitFor();
 *         },
 *       },
 *     ],
 *   },
 *   {
 *     // Logged in; its file names start with "editor--".
 *     user: 'editor',
 *     password: 'editor-fixture-password',
 *     pages: [{ name: 'admin-content', path: '/admin/content', mask: ['.last-saved'] }],
 *   },
 * ]
 */
export const users: VisualUser[] = [
  {
    user: 'anonymous',
    pages: [{ name: 'frontpage', path: '/' }],
  },
];

/**
 * Where a user's login session is saved by auth.setup.ts.
 *
 * @param user - the user's name from users
 * @returns the session file's path
 */
export const sessionFile = (user: string): string => path.join(__dirname, '.auth', `${user}.json`);

/**
 * Returns the box of the first element matching the selector, in page
 * coordinates and rounded out to whole pixels to prevent fractional pixels
 * from causing mismatches between runs.
 */
export const wholePixelBox = async (
    page: Page,
    selector: string,
): Promise<{ x: number; y: number; width: number; height: number }> => {
  const locator = page.locator(selector).first();
  await locator.waitFor();
  const box = await locator.boundingBox();
  if (!box) {
    throw new Error(`${selector} isn't visible`);
  }
  // boundingBox() is relative to the viewport; the clip is in page coordinates.
  const scrollY = await page.evaluate(() => window.scrollY);
  const scrollX = await page.evaluate(() => window.scrollX);
  const x = Math.floor(box.x + scrollX);
  const y = Math.floor(box.y + scrollY);
  return {
    x,
    y,
    width: Math.ceil(box.x + scrollX + box.width) - x,
    height: Math.ceil(box.y + scrollY + box.height) - y,
  };
};