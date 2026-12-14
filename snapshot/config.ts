import fs from 'node:fs';
import path from 'node:path';

// Reads the project's tests/visual/pages.json (copied to project/ by run.sh)
// and normalises the flat and the users format into one shape.

export const SNAPSHOT_DIR = __dirname;
export const PROJECT_DIR = path.join(SNAPSHOT_DIR, 'project');
export const BASELINE_DIR = path.join(SNAPSHOT_DIR, 'baseline');
export const SCREENSHOTS_DIR = path.join(SNAPSHOT_DIR, 'screenshots');
export const AUTH_DIR = path.join(SNAPSHOT_DIR, '.auth');

export const ANONYMOUS = 'anonymous';

export interface PageEntry {
  name: string;
  path: string;
  selector?: string;
  fullPage?: boolean;
  mask?: string[];
  waitFor?: string;
}

export interface UserGroup {
  user: string;
  /** Login name, e.g. an e-mail address; defaults to user. */
  username?: string;
  password?: string;
  pages: PageEntry[];
}

export interface LoginConfig {
  path: string;
  username: string;
  password: string;
  submit: string;
  loggedIn: string;
}

export interface VisualConfig {
  login: LoginConfig;
  users: UserGroup[];
}

// Drupal is the default project type.
const LOGIN_DEFAULTS: LoginConfig = {
  path: '/user/login',
  username: '#edit-name',
  password: '#edit-pass',
  submit: '#edit-submit',
  loggedIn: 'body.user-logged-in',
};

// Names end up in file names split on "--", so they must not contain it.
const NAME_PATTERN = /^[A-Za-z0-9_]+(-[A-Za-z0-9_]+)*$/;

export function assertValidName(name: unknown, what: string): asserts name is string {
  if (typeof name !== 'string' || !NAME_PATTERN.test(name)) {
    throw new Error(`pages.json: invalid ${what} ${JSON.stringify(name)} (letters, digits, _ and single dashes only)`);
  }
}

let cached: VisualConfig | undefined;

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

    return { user: group.user, username: group.username, password: group.password, pages };
  });

  cached = { login: { ...LOGIN_DEFAULTS, ...raw.login }, users };
  return cached;
}

export function authFile(user: string): string {
  return path.join(AUTH_DIR, `${user}.json`);
}
