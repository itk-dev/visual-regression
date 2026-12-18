# Visual tests

Screenshots of the site, taken with [Playwright](https://playwright.dev)
into `tests/visual/snapshots/`, and a test that fails when the site no longer
matches them.

This is an example: change it as the project needs. If an overview is to
read the project's screenshots, keep [its conventions](#conventions).

```
tests/visual/
  users.ts                           what to screenshot, as which user
  pages.spec.ts                      one test per page in users.ts
  auth.setup.ts                      logs the users in (Drupal's form by default)
  *.spec.ts                          your own tests, e.g. an opened menu
  playwright.config.ts               viewports, locale, threshold, where screenshots go
  package.json, package-lock.json    the Playwright version
  Taskfile.yml                       visual:update and visual:test
  docker-compose.visual.example.yml  the service to copy into the project's compose setup
  .github/workflows/visual.yml       optional CI workflow, to move to the project's .github/
  snapshots/                         the screenshots
```

## Adding it to a project

1. Copy `tests/visual/` from here to `tests/visual/` in the project.
2. Copy the `playwright` service from
   `tests/visual/docker-compose.visual.example.yml`
   into the project's compose setup (e.g. `docker-compose.override.yml`).
   Adjust the network and `BASE_URL` if the site isn't `nginx:8080` on `app`.
3. Include the tasks in the project's `Taskfile.yml`:

   ```yaml
   includes:
     visual: tests/visual/Taskfile.yml
   ```
4. For the CI check (optional): move
   `tests/visual/.github/workflows/visual.yml` to the project's own
   `.github/workflows/` (GitHub only runs workflows from there). Otherwise
   delete `tests/visual/.github/`.
5. Adapt the files to the project:
   - `.github/workflows/visual.yml`, if you use it: fill in the step that
     installs the site with fixtures.
   - `tests/visual/users.ts`: the project's pages, and its fixture users.
   - `tests/visual/auth.setup.ts`: the login form's path and selectors, if
     the site isn't Drupal.
   - `tests/visual/playwright.config.ts`: only if the project needs other
     viewports, locale or timezone.
6. Run `task visual:update`, and decide whether to
   [commit the screenshots](#committing-the-screenshots).

## Using it

The site must be installed and running with fixtures before either task:
they only take the screenshots.

| | |
|---|---|
| `task visual:update` | Screenshots the site. Only screenshots that changed are rewritten, so an unchanged one stays the same file. |
| `task visual:test` | Fails if the site no longer matches the screenshots in `tests/visual/snapshots/`. What the CI workflow runs. |
| `task visual:update -- --grep frontpage` | Extra arguments go to Playwright. |

When the test fails, `tests/visual/playwright-report/index.html` shows the
old, new and diff image of each difference. In CI, it's uploaded as the
`playwright-report` artifact of the run.

**Removing a page:** delete its screenshots from `tests/visual/snapshots/`
yourself. Playwright doesn't remove screenshots no test takes any more.

## Committing the screenshots

Optional. Without committing, the screenshots stay on your machine: you can
compare the site with how it looked before your change, but no one else can.
Add `/snapshots/` to `tests/visual/.gitignore` to keep them out of git.

Committing them gives:

- **a shared baseline:** everyone, and CI, compares with the same
  screenshots;
- **the history:** each commit and tag holds how the site looked then, and a
  change to the site comes with its new screenshots in the same PR;
- **the CI check:** it compares with the screenshots in the checkout, so it
  needs them committed;
- **an overview:** it reads the screenshots from git (see
  [Conventions](#conventions)).

Commit new screenshots with the change that caused them.

> [!WARNING]
> Committed screenshots are as public as the repo: use fixture data only.

## What to screenshot

Most pages are an entry in `users.ts`. The example above `users` shows
every option: an element instead of the whole page (`selector`), masks,
an expected status, a step before the screenshot (`prepare`), and a
logged-in user.

Write a spec of your own when a screenshot needs several steps, behaves
differently on mobile, or a test takes more than one screenshot:

```ts
// tests/visual/menu.spec.ts
import { test, expect } from '@playwright/test';
import { sessionFile } from './users';

test('main-menu-open', async ({ page, isMobile }) => {
  await page.goto('/');
  if (isMobile) {
    await page.getByRole('button', { name: 'Menu' }).click();
  } else {
    await page.locator('nav.main-menu li.has-children').first().hover();
  }
  await expect(page.locator('nav.main-menu .submenu').first()).toBeVisible();

  await expect(page).toHaveScreenshot('main-menu-open.png');
});

test.describe('editor', () => {
  test.use({ storageState: sessionFile('editor') });

  test('operations-dropdown', async ({ page, isMobile }) => {
    test.skip(isMobile, 'the admin UI is only checked on desktop');
    await page.goto('/admin/content');
    await page.locator('.dropbutton-toggle button').first().click();
    // Logged-in screenshots start with the user's name.
    await expect(page.locator('table').first()).toHaveScreenshot('editor--operations-dropdown.png');
  });
});
```

## Stable screenshots

A screenshot that differs from run to run fails the test for no reason.

- **Wait for the result** of a click or hover (`toBeVisible()`) before the
  screenshot. `toHaveScreenshot` also waits until two screenshots in a row
  match, which covers most transitions.
- **Mask what changes on every run**: dates, times, random content,
  carousels, ads.
- **Use the same fixture data every run.** Load the fixtures again before
  each run.
- **Prefer `main` to the whole page** for content pages, and screenshot the
  header and footer once on their own. Otherwise a header change shows on
  every page.
- **Desktop and mobile both run every test.** Branch on `isMobile`, or skip
  one with `test.skip(isMobile, …)`.

## Conventions

Only needed if an overview reads the project. It reads the committed
screenshots from the project's branches and tags with git, and relies on:

- the screenshots being in `tests/visual/snapshots/`, in one flat folder;
- their names being `[user--]name--viewport.png`: names of letters, digits,
  `_` and single dashes, the user left out for anonymous pages;
- the Playwright version being in `tests/visual/package.json`, to flag
  comparisons across an upgrade.

## Rendering

Screenshots taken on one machine can be compared on another (a colleague's,
or CI), so they must render the same:

- **The Playwright image's tag matches `package.json`.** The image has the
  browser that Playwright version was released with, and Playwright only
  finds that one: if they differ, it stops with an error about a missing
  browser. Keep the version exact in `package.json` (no `^`).
- **It always runs as `linux/amd64`**, like GitHub's runners. Apple Silicon
  Macs run it through emulation, which is slower but renders the same.
- **The threshold is 0.1**, stricter than Playwright's default of 0.2, which
  let a dark blue to dark green header pass.

**Upgrading Playwright:** change the version in `tests/visual/package.json`
and in the `playwright` service's image tag in the project's compose setup,
run `npm install` in `tests/visual/` for the lock file, then
`task visual:update`.
