import fs from 'node:fs';
import path from 'node:path';

// Reads the project's tests/visual/pages.json (copied to project/ by run.sh)
// and normalises the flat and the users format into one shape.

/** The tooling's own directory, .vr/snapshot/ in a project. */
export const SNAPSHOT_DIR = __dirname;

/** The project's tests/visual/, copied in by run.sh. */
export const PROJECT_DIR = path.join(SNAPSHOT_DIR, 'project');

/** The unpacked baseline snapshot's screenshots, compared against. */
export const BASELINE_DIR = path.join(SNAPSHOT_DIR, 'baseline');

/** Where this run's screenshots are saved. */
export const SCREENSHOTS_DIR = path.join(SNAPSHOT_DIR, 'screenshots');

/** The saved login sessions, one file per user. */
export const AUTH_DIR = path.join(SNAPSHOT_DIR, '.auth');

/** The user name for pages taken without logging in. */
export const ANONYMOUS = 'anonymous';

/** One page to screenshot, as listed in pages.json. */
export interface PageEntry {
  /** Image name, unique per user. */
  name: string;
  /** URL path relative to the base URL. */
  path: string;
  /**
   * Screenshot only this element (the first match). Defaults to the
   * top-level selector in pages.json; null takes the whole page.
   */
  selector?: string | null;
  /** Full scroll height (default) or only the visible viewport. */
  fullPage?: boolean;
  /** Selectors to paint over. */
  mask?: string[];
  /** Selector to wait for before the screenshot. */
  waitFor?: string;
}

/** A user and the pages screenshotted as that user. */
export interface UserGroup {
  /** Label used in file names: "anonymous" or e.g. a role. */
  user: string;
  /** Login name, e.g. an e-mail address; defaults to user. */
  username?: string;
  /** The fixture password; required for any user except anonymous. */
  password?: string;
  /** The pages to screenshot as this user. */
  pages: PageEntry[];
}

/** How to log in: the login form's path and selectors. */
export interface LoginConfig {
  /** Path of the login form. */
  path: string;
  /** Selector for the username field. */
  username: string;
  /** Selector for the password field. */
  password: string;
  /** Selector for the submit button. */
  submit: string;
  /** A selector that only exists after a successful login. */
  loggedIn: string;
}

/** pages.json, normalised. */
export interface VisualConfig {
  /** The login form, with defaults filled in. */
  login: LoginConfig;
  /** Every user with their pages; the flat format becomes one anonymous user. */
  users: UserGroup[];
}

/** Drupal's login form, the default project type. */
const LOGIN_DEFAULTS: LoginConfig = {
  path: '/user/login',
  username: '#edit-name',
  password: '#edit-pass',
  submit: '#edit-submit',
  loggedIn: 'body.user-logged-in',
};

/** Valid user and page names. They end up in file names split on "--", so they must not contain it. */
const NAME_PATTERN = /^[A-Za-z0-9_]+(-[A-Za-z0-9_]+)*$/;

/**
 * Checks that a user or page name can be used in file names.
 *
 * @param name - the value to check
 * @param what - what the name is, for the error message (e.g. "page name")
 * @throws Error if the name isn't a string of letters, digits, `_` and single dashes
 */
export function assertValidName(name: unknown, what: string): asserts name is string {
  if (typeof name !== 'string' || !NAME_PATTERN.test(name)) {
    throw new Error(`pages.json: invalid ${what} ${JSON.stringify(name)} (letters, digits, _ and single dashes only)`);
  }
}

/** The config once loaded; every spec file in a worker reads the same file. */
let cached: VisualConfig | undefined;

/**
 * Reads, validates and normalises the project's pages.json. Without a
 * pages.json there are no users, so only the project's own specs run.
 *
 * @returns the normalised config, read once per process
 * @throws Error if pages.json isn't valid JSON or breaks one of its rules
 */
export function loadConfig(): VisualConfig {
  if (cached) {
    return cached;
  }

  const file = path.join(PROJECT_DIR, 'pages.json');
  if (!fs.existsSync(file)) {
    cached = { login: LOGIN_DEFAULTS, users: [] };
    return cached;
  }

  let raw: any;
  try {
    raw = JSON.parse(fs.readFileSync(file, 'utf8'));
  } catch (error) {
    throw new Error(`pages.json: ${(error as Error).message}`);
  }

  if (raw.pages && raw.users) {
    throw new Error('pages.json: use either "pages" or "users", not both');
  }
  if (raw.selector !== undefined && typeof raw.selector !== 'string') {
    throw new Error('pages.json: the top-level "selector" must be a string');
  }

  const groups: any[] = raw.users ?? [{ user: ANONYMOUS, pages: raw.pages ?? [] }];
  if (!Array.isArray(groups)) {
    throw new Error('pages.json: "users" must be an array');
  }

  const seenUsers = new Set<string>();
  const users = groups.map((group): UserGroup => {
    assertValidName(group.user, 'user');
    if (seenUsers.has(group.user)) {
      throw new Error(`pages.json: user "${group.user}" is listed twice`);
    }
    seenUsers.add(group.user);
    if (group.user !== ANONYMOUS && typeof group.password !== 'string') {
      throw new Error(`pages.json: user "${group.user}" needs a password`);
    }
    if (group.username !== undefined && typeof group.username !== 'string') {
      throw new Error(`pages.json: "username" of user "${group.user}" must be a string`);
    }

    const pages = group.pages ?? [];
    if (!Array.isArray(pages)) {
      throw new Error(`pages.json: "pages" of user "${group.user}" must be an array`);
    }
    const seenNames = new Set<string>();
    for (const page of pages) {
      assertValidName(page.name, 'page name');
      if (seenNames.has(page.name)) {
        throw new Error(`pages.json: page name "${page.name}" is used twice for user "${group.user}"`);
      }
      seenNames.add(page.name);
      if (typeof page.path !== 'string' || !page.path.startsWith('/')) {
        throw new Error(`pages.json: page "${page.name}" needs a path starting with "/"`);
      }
    }

    // The top-level selector (e.g. "main") applies to pages that don't set their own.
    const withDefaults = pages.map((page: PageEntry) =>
      'selector' in page || raw.selector === undefined ? page : { ...page, selector: raw.selector },
    );

    return { user: group.user, username: group.username, password: group.password, pages: withDefaults };
  });

  cached = { login: { ...LOGIN_DEFAULTS, ...raw.login }, users };
  return cached;
}

/**
 * The file a user's login session is saved to.
 *
 * @param user - the user's label from pages.json
 * @returns the path of the user's session file in AUTH_DIR
 */
export function authFile(user: string): string {
  return path.join(AUTH_DIR, `${user}.json`);
}
