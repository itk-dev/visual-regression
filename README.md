# Visual regression

Shows what visually changes on a site from one release to the next.

For each release, a developer screenshots the site with Playwright and
commits the screenshots to the project, next to the code. They're compared
with the previous release's screenshots, which git already has in that
release's tag. A check on the release PR makes sure the screenshots are
there and comments what changed. The overview on GitHub Pages shows the
changes with old, new and diff images.

**Only the projects listed in [`projects.json`](projects.json) are shown on
the overview.** It reads nothing else: it doesn't search GitHub for repos that
use the tooling. Adding or removing a project is a reviewed PR to
`projects.json`.

```
developer, on release/X.Y.Z with the site running on fixtures
  ├─ task visual:release    the visual-regression compose service (this
  │                         repo's Docker image) screenshots the site and
  │                         compares it with the previous release's tag
  │                         → tests/visual/snapshots/
  └─ commit it in the release PR

release PR (the project's .github/workflows/visual.yml → check.yml@main)
  fails until the screenshots are of X.Y.Z, comments what changed

this repo, every 30 minutes (site.yml)
  for each project in projects.json, read tests/visual/snapshots/ from its
  release branches and tags → static site on Pages
```

- `snapshot/`: the tooling: `vr.sh`, run by the project's tasks from the
  Docker image built by the [`Dockerfile`](Dockerfile), and `check.sh`, run by
  the release PR check.
- `site/`: the overview build (plain PHP + Twig, ITK Aarhus design system).
- `examples/`: files a project copies, at the paths they have in a project.
- `projects.json`: the only projects the overview shows.

Only **public repos** take part: the overview reads the projects with git,
without credentials, so a repo that isn't public shows as an error and
nothing of it is published. No secrets need to be set up.

## In a project

```
tests/visual/
  pages.json          what to screenshot
  *.spec.ts           optional custom specs
  snapshots/          the newest release's screenshots
    screenshots/
    diffs/            what changed since the previous release
    manifest.json     which release, compared with which, what changed
```

There's one folder, always holding the newest release. Git keeps the older
ones: each release's tag has its screenshots, and that's what the next
release is compared with. A screenshot that didn't change keeps the previous
file exactly, so git stores it only once.

## Adding a project

1. **Check the fixtures.** The site is screenshotted with the project's
   fixture data and the images are public. See the
   [fixtures checklist](#fixtures-checklist).
2. **Copy the example files** into the project (`-n` keeps existing files):

   ```sh
   git clone --depth 1 https://github.com/itk-dev/visual-regression /tmp/visual-regression
   cp -rn /tmp/visual-regression/examples/. .
   ```

   This adds:
   - `docker-compose.visual.yml`: the `visual-regression` service, which runs
     the tooling's Docker image (built from this repo's
     [`Dockerfile`](Dockerfile)) with the project mounted. Nothing else of the
     tooling is added to the project.
   - `.github/workflows/visual.yml`: the release PR check.
   - `tests/visual/pages.json`: what to screenshot.

   Include the compose file where the project includes its other compose
   files, e.g. in `docker-compose.override.yml`:

   ```yaml
   include:
     - docker-compose.visual.yml
   ```

3. **Add the task** to the project's `Taskfile.yml`. It fetches the tags (the
   previous release's screenshots come from its tag) and should reset the
   site to fixture data, with the project's own task:

   ```yaml
     visual:release:
       desc: Screenshot this release and compare it with the previous one
       cmds:
         - git fetch --tags --quiet
         # Reset the site to fixture data, e.g.:
         # - task fixtures:load
         - task compose -- run --rm visual-regression release {{.CLI_ARGS}}
   ```

   The service screenshots the site at `http://nginx:8080` on the project's
   `app` network, and fetches the newest image on every run.
4. **Collapse the screenshots in PRs** (optional), in `.gitattributes`:

   ```
   tests/visual/snapshots/** linguist-generated=true
   ```

   This collapses the images in PR diffs (they can still be opened). To ask
   the project lead to review visual changes, make them code owner of the
   screenshots in `.github/CODEOWNERS`:

   ```
   /tests/visual/snapshots/ @their-github-user
   ```

5. **Extend `tests/visual/pages.json`** with the project's own pages (see
   [Defining what to screenshot](#defining-what-to-screenshot)).
6. **Add the project to `projects.json`** with a PR to this repo:

   ```json
   { "projects": [{ "repo": "itk-dev/my-project", "name": "My project" }] }
   ```

   `name` is optional (the repo name is used). The overview rebuilds when the
   PR is merged.

The first release has nothing to compare with, so all its screenshots show as
new. To compare it with the current production version instead, take that
version's screenshots first (see
[Screenshotting an earlier version](#screenshotting-an-earlier-version)).

## Releasing

On the release branch, with the site running:

```sh
task visual:release      # the version is taken from the release/X.Y.Z branch
```

It screenshots the site, compares it with the previous release (the highest
`X.Y.Z` or `vX.Y.Z` tag below this version), prints what changed and replaces
`tests/visual/snapshots/` with the result. A page that doesn't answer, a
selector that isn't found or a failed login stops it without touching the
folder. Then:

1. **Look at the changes.** The diffs are in `tests/visual/snapshots/diffs/`;
   the overview shows them with a slider once the release branch is pushed.
2. **Commit `tests/visual/snapshots/`** in the release PR. Committing them
   accepts the changes; the code owner reviews them in the PR.

The PR check comments the changes and fails until the committed screenshots
are of the release ("You need to update vr images!"). It warns, without
failing, when files changed after the screenshots were taken (it can't tell
whether they affect the site's look), when they weren't compared with the
previous release, or when that release was taken with other tooling.

After a late change that may affect the look, run `task visual:release`
again. It always compares with the previous release's tag, never with its
own earlier result.

Tagging the release stores its screenshots in the tag, so the next release
is compared with them.

### Rendering the same on every machine

Screenshots from different machines are compared, so they must render
alike. The image is published for `linux/amd64` only, like GitHub's
runners, so every machine runs the same browser build. On Apple Silicon,
Docker Desktop emulates that (enable "Use Rosetta for x86_64/amd64
emulation" in its settings); it's slower than native. Each manifest records
the CPU architecture, and a comparison across different ones is flagged.

### Other setups

The service assumes ITK's Docker setup: an `nginx` service answering on
port 8080 on the `app` network. For another address, set `BASE_URL` in
`docker-compose.visual.yml`:

```yaml
    environment:
      - BASE_URL=http://web:80
```

### Screenshotting an earlier version

A tag from before the project used the tooling has no screenshots. To give
the first release something to compare with, screenshot the latest tag with
the default branch's specs, and commit the result to the default branch:

```sh
git switch --detach 1.2.3
git checkout develop -- tests/visual   # the specs, staged in this checkout
# start the site and load fixtures
task visual:release -- 1.2.3
git switch develop                     # the screenshots come along, uncommitted
git add tests/visual/snapshots && git commit -m "Add the screenshots of 1.2.3"
```

When the previous release's tag has no screenshots, `task visual:release`
compares with the committed ones if they're of an earlier version.

## Defining what to screenshot

Everything lives in the project's `tests/visual/`: a `pages.json` path list,
optional Playwright specs, or both.

### `pages.json`

```json
{
  "pages": [
    { "name": "frontpage",        "path": "/" },
    { "name": "news-list",        "path": "/news" },
    { "name": "article",          "path": "/news/fixture-article-1", "mask": [".published-date"] },
    { "name": "contact",          "path": "/contact", "fullPage": false },
    { "name": "frontpage-footer", "path": "/", "selector": "footer" }
  ]
}
```

| Field | Meaning | Default |
|---|---|---|
| `name` | Image name, unique per user. Letters, digits, `_` and single `-`. | required |
| `path` | URL path on the site; must exist in the fixture data | required |
| `selector` | Screenshot only this element (the first match); `null` for the whole page | the top-level `selector`, or the whole page |
| `fullPage` | `true` = full scroll height, `false` = visible viewport only | `true` |
| `mask` | Selectors to paint over (dates, carousels, embeds) | none |
| `waitFor` | Selector to wait for before the screenshot | none |

**Only the main content:** a top-level `selector` applies to every page that
doesn't set its own. With `"selector": "main"`, a change to the header or
footer doesn't show up on every page, only in the shots of those elements:

```json
{
  "selector": "main",
  "pages": [
    { "name": "frontpage", "path": "/" },
    { "name": "header",    "path": "/", "selector": "header" },
    { "name": "footer",    "path": "/", "selector": "footer" },
    { "name": "full-page", "path": "/", "selector": null }
  ]
}
```

It applies to `pages.json` only; custom specs pass `element` to `snap()`.

Each page is taken at two viewports, `desktop` (1280×800) and `mobile`
(375×667), and saved as `<name>--<viewport>.png`. A page that doesn't answer
2xx, or a selector that isn't found, fails the run: a broken spec never looks
like a visual change.

### Logged-in pages

Wrap the pages in `users` to screenshot them as fixture users:

```json
{
  "users": [
    { "user": "anonymous", "pages": [{ "name": "frontpage", "path": "/" }] },
    {
      "user": "editor",
      "password": "editor-fixture-password",
      "pages": [
        { "name": "admin-content", "path": "/admin/content", "mask": [".last-saved"] }
      ]
    }
  ]
}
```

Each user logs in once per run, and every viewport reuses the session.
Logged-in images are named `<user>--<name>--<viewport>.png`. If the login
doesn't work the run fails with `login failed for <user>`.

`user` is used in file names, so it may only contain letters, digits, `_` and
single `-`. When the login name is something else, like an e-mail address,
set `username`; `user` then works as a label, typically the role:

```json
{ "user": "admin", "username": "admin@example.com", "password": "password", "pages": [] }
```

The login form defaults to Drupal's, so Drupal projects can leave `login`
out. Other projects set the fields that differ:

| Field | Meaning | Default (Drupal) |
|---|---|---|
| `login.path` | Path of the login form | `/user/login` |
| `login.username` | Username field | `#edit-name` |
| `login.password` | Password field | `#edit-pass` |
| `login.submit` | Submit button | `#edit-submit` |
| `login.loggedIn` | A selector that only exists after logging in | `body.user-logged-in` |

### Custom specs

For interactive states (an open menu, form errors, a dialog) add
`tests/visual/*.spec.ts`:

```ts
import { test } from '@playwright/test';
import { snap } from 'visual-regression/snap';

test('main menu open', async ({ page }) => {
  await page.goto('/');
  await page.getByRole('button', { name: 'Menu' }).click();
  await snap(page, 'menu-open');
});
```

`snap(page, name, { element?, fullPage?, mask? })` disables animations, applies
masks, waits for fonts and network idle, saves the screenshot and compares it
with the previous release. Logged in, using a user from `pages.json`:

```ts
import { test } from 'visual-regression/test';
import { snap } from 'visual-regression/snap';

test.use({ vrUser: 'editor' });

test('media dialog', async ({ page }) => {
  await page.goto('/admin/content/media');
  await page.getByRole('button', { name: 'Add media' }).click();
  await snap(page, 'media-dialog', { element: '[role="dialog"]' });
});
```

Neither import is installed in the project. The specs are copied into the
image's tooling and run there, with its Playwright version.

### Guidelines

- A few **full pages** for overall layout.
- **Element shots** for shared components (header, footer, cards). They're
  less noisy.
- **Specs** for interactive states.
- **Logged-in users** for the backend pages editors use. Mask more there:
  "last login", status reports and cron times change on every run.
- **Pages that change session state affect the user's other pages.** All of a
  user's pages share one login session and run in parallel, so a page that
  records something in the session (e.g. a search shown under "recent
  searches") changes the others at random. Give such a page its own user.

## Results

| Status | Meaning |
|---|---|
| `changed` | Differs from the previous release. The overview shows old, new (with a slider) and the diff. |
| `added` | Not in the previous release: a new page, or the first release. |
| `removed` | In the previous release but not taken any more. |
| `unchanged` | Identical within Playwright's per-pixel threshold (0.2). |

## Updating the overview

The overview rebuilds every 30 minutes, reading each listed project's open
release branches, its newest 6 version tags and its default branch. To update it straight away, run its workflow,
optionally converting one project's folders again:

```sh
gh workflow run site.yml --repo itk-dev/visual-regression
gh workflow run site.yml --repo itk-dev/visual-regression -f project=itk-dev/my-project
```

## Fixtures checklist

- [ ] All data is fake: no real names, emails, addresses or internal URLs.
- [ ] The pages in `pages.json` exist in the fixtures, with stable content
      (no "today", random order or live feeds, or mask them).
- [ ] Fixture users exist only in fixtures.
