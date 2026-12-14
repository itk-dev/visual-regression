# Visual regression

Shows what will visually change on a site when its upcoming release goes out.

Each open `release/X.Y.Z` branch of a participating project is screenshotted
with Playwright and compared with the previous release tag (e.g.
`release/1.2.3` against `1.2.2`). The overview on GitHub Pages shows the
comparison and the changed images for each project.

**Only the projects listed in [`projects.json`](projects.json) are checked and
shown.** The overview reads nothing else: it doesn't search GitHub for repos
that use the workflow. A project that runs the workflow but isn't listed
still stores its snapshots on its own `visual-snapshots` pre-release, but it
doesn't appear on the overview. Adding or removing a project is a reviewed
PR to `projects.json`.

```
project push to release/** or a tag
  └─ .github/workflows/visual.yml (in the project)
       └─ snapshot.yml@<version> (this repo)
            start the site with fixtures → screenshot → compare with the previous tag
            → vr--<kind>--<version>.zip on the project's "visual-snapshots" pre-release

this repo, every 30 minutes
  └─ site.yml: for each project in projects.json (and only those), download its zips
               → static site on Pages
```

- `snapshot/`: the tooling that runs in each project's workflow, and locally.
- `site/`: the overview build (plain PHP + Twig, ITK Aarhus design system).
- `examples/`: files a project copies, at the paths they have in a project.
- `projects.json`: the only projects the overview checks and shows.
- `plan.md`: the design, its decisions and the rejected alternatives.

Only **public repos** take part: a listed repo that isn't public is shown as
"skipped (not public)" and nothing of it is published. No secrets need to be
set up; the workflows only use GitHub's automatic `GITHUB_TOKEN`.

## Adding a project

1. **Check the fixtures.** The site is screenshotted with the project's
   fixture data and the images are public. See the
   [fixtures checklist](#fixtures-checklist).
2. **Copy the example files** into the project:

   ```sh
   git clone --depth 1 https://github.com/itk-dev/visual-regression /tmp/visual-regression
   cp -r /tmp/visual-regression/examples/. .
   ```

   This adds `.github/workflows/visual.yml` and `tests/visual/pages.json`.
3. **Adjust `.github/workflows/visual.yml`:**
   - `start-command`: the project's existing task that installs the site with
     fixtures and starts it (the one its other CI tests use).
   - `base-url`: leave it out for ITK's Docker setup; the address is then
     found from the port Docker gives the `nginx` service (container port
     8080). Set it only when the site answers somewhere else on the runner.
4. **Extend `tests/visual/pages.json`** with the project's own pages (see
   [Defining what to screenshot](#defining-what-to-screenshot)).
5. **Check release scripts.** The workflow creates a pre-release, and with it
   a git tag, called `visual-snapshots`. The caller workflow ignores it, but
   anything that looks up "the latest tag" must only look at version tags,
   e.g. `git describe --tags --match '[0-9]*'`.
6. **Recommended:**
   - add the [`visual-regression:screenshots` task](#running-locally),
   - add `.vr/` to `.gitignore`,
   - add [Dependabot](#tooling-versions) for tooling upgrades.
7. **Merge, then backfill the first baseline:** in the project, run the
   *Visual regression* workflow manually (Actions → Run workflow) with the
   latest tag, e.g. `1.2.2`. Until a tag has a snapshot, every screenshot shows
   as new.
8. **Add the project to `projects.json`** with a PR to this repo. Until it's
   listed there, the overview ignores the project, even though its snapshots
   are already being taken:

   ```json
   { "projects": [{ "repo": "itk-dev/my-project", "name": "My project" }] }
   ```

   `name` is optional (the repo name is used). The overview rebuilds when the
   PR is merged.

From then on every push to a `release/**` branch and every version tag is
snapshotted. A tag created before `tests/visual/` existed uses the default
branch's specs; the overview notes when that happened.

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
| `path` | URL path relative to `base-url`; must exist in the fixture data | required |
| `selector` | Screenshot only this element (the first match) | whole page |
| `fullPage` | `true` = full scroll height, `false` = visible viewport only | `true` |
| `mask` | Selectors to paint over (dates, carousels, embeds) | none |
| `waitFor` | Selector to wait for before the screenshot | none |

Each page is taken at two viewports, `desktop` (1280×800) and `mobile`
(375×667), and saved as `<name>--<viewport>.png`. A page that doesn't answer
2xx, or a selector that isn't found, fails the job: a broken spec never looks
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
doesn't work the job fails with `login failed for <user>`.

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

Fixture passwords are public (they're in `pages.json` in a public repo). See
the [security checklist](#security-checklist).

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
with the baseline. Logged in, using a user from `pages.json`:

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

Neither import is installed in the project. The specs are copied into this
repo's `snapshot/` and run there, with this repo's Playwright version.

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

## Running locally

Add this task to the project's `Taskfile.yml`. It screenshots the site that
is **already running**, with the same tooling version, container and browser
as CI. It never installs the site or loads fixtures; run the project's
install-with-fixtures task first for screenshots that match CI.

```yaml
tasks:
  visual-regression:screenshots:
    desc: Take visual regression screenshots of the running site (same tooling and browser as CI)
    vars:
      VR_VERSION:
        sh: grep -oE 'snapshot\.yml@[^[:space:]]+' .github/workflows/visual.yml | cut -d@ -f2
    env:
      BASE_URL: '{{.BASE_URL | default "http://localhost:8080"}}'
      BASELINE: '{{.BASELINE | default ""}}'
    cmds:
      - rm -rf .vr && git clone --quiet --depth 1 --branch {{.VR_VERSION}} https://github.com/itk-dev/visual-regression .vr
      - .vr/snapshot/run.sh
```

```sh
task visual-regression:screenshots BASE_URL=http://my-project.local.itkdev.dk
task visual-regression:screenshots BASE_URL=http://my-project.local.itkdev.dk BASELINE=1.2.2
```

- Screenshots land in `.vr/snapshot/screenshots/`. Nothing is uploaded.
- With `BASELINE`, that tag's snapshot is downloaded and compared against;
  diffs land in `.vr/snapshot/diffs/` and the result in
  `.vr/snapshot/manifest.json`.
- Needs Docker, git, curl and unzip. On Linux the container uses the host
  network. On macOS/Windows, `localhost` is mapped to the host and other host
  names (like `*.local.itkdev.dk`) are pointed at the host.

## Results

| Status | Meaning |
|---|---|
| `changed` | Differs from the baseline. The overview shows old, new (with a slider) and the diff. |
| `added` | No baseline image: a new page, or no earlier snapshot. |
| `removed` | In the baseline but not taken any more. |
| `unchanged` | Identical within Playwright's per-pixel threshold (0.2). |

A snapshot's comparison is fixed when it's taken. After a tooling upgrade,
re-run a ref manually to refresh it.

Each project keeps the snapshots of its 5 newest tags plus one per open
release branch. The overview links each tag to the one before it (history)
for as long as both are kept.

## Tooling versions

Projects pin this repo's workflow to an exact version (`snapshot.yml@1.2.0`),
so a baseline and a release branch are always screenshotted the same way.

- **patch:** fixes that don't affect rendering.
- **minor:** backwards-compatible features, e.g. a new `pages.json` option.
- **major:** breaking changes, or anything that changes rendering or
  comparison (Playwright upgrade, waits, threshold).

To get upgrades as PRs, add to the project's `.github/dependabot.yml`:

```yaml
version: 2
updates:
  - package-ecosystem: github-actions
    directory: /
    schedule: { interval: weekly }
```

Merge a tooling upgrade right after a project release, so the next baseline
uses the new version, or re-snapshot the latest tag manually.

## Fixtures checklist

- [ ] All data is fake: no real names, emails, addresses or internal URLs.
- [ ] The pages in `pages.json` exist in the fixtures, with stable content
      (no "today", random order or live feeds, or mask them).
- [ ] Fixture users exist only in fixtures (see below).
- [ ] The install task works on a clean CI runner and the site answers on
      the runner when it's done.

## Security checklist

- [ ] Only repos in `projects.json` are shown. Changes go through a reviewed
      PR, and the build skips repos that aren't public.
- [ ] Logged-in pages are screenshotted only as **fixture users** on fixture
      content.
- [ ] **Fixture users never exist on any reachable environment** (production,
      staging, test servers). Their passwords are public.
- [ ] Backend screenshots are public. Leave out or mask anything showing
      module versions, server paths or configuration (status reports,
      "available updates").
- [ ] Project workflows trigger only on `release/**`, version tags and
      `workflow_dispatch`. Never `pull_request_target` or fork PRs.
- [ ] Only trusted maintainers can push tags to this repo: a tag is what
      projects run with write access.
- [ ] Workflows never print env vars or config dumps; CI logs are public.

## Maintaining this repo

### Releasing the tooling

```sh
scripts/release.sh 1.2.0
git push origin main 1.2.0
```

The script writes the version into `TOOLING_REF` in `snapshot.yml` and into
`examples/.github/workflows/visual.yml`, tags that commit, and then sets
`TOOLING_REF` back to `main` (for projects on `@main` during a pilot).

### The overview

- Pages must use **GitHub Actions** as its source (Settings → Pages), and the
  `github-pages` environment must allow deploys from `main`.
- `site.yml` runs every 30 minutes, on pushes to `projects.json` or `site/`,
  and manually. A manual run with a project (`owner/repo`) re-downloads that
  project's snapshots instead of using the cache.
- `keepalive.yml` re-enables the scheduled workflows monthly, since GitHub
  disables schedules after 60 days without activity.
- The overview's look comes from the ITK Aarhus design system, whose CSS and
  emblems are copied into `site/public-assets/design-system/`. Its
  `README.md` says which version and how to update.

Preview the overview locally from zips on disk
(`<dir>/<owner>/<repo>/vr--*.zip`), or from GitHub without `--local`:

```sh
docker compose run --rm phpfpm composer install --working-dir=site
docker compose run --rm --volume /path/to/zips:/zips phpfpm php site/bin/build.php --local=/zips
docker compose run --rm --publish 8000:8000 phpfpm php -S 0.0.0.0:8000 -t site/build
```

PHP runs in ITK's `itkdev/php8.3-fpm` image (`docker-compose.yml`), locally
and in `site.yml`, so only Docker is needed.

## Check during the first pilot

These were tested locally with the real Playwright container against a test
site, but not yet on GitHub:

| What | How to check |
|---|---|
| The workflow checks out its tooling at `TOOLING_REF` | The *Check out the tooling* step uses the expected ref. |
| The baseline is found and downloaded | A release branch run logs "Comparing with X.Y.Z". |
| Same ref twice gives 0 changes on the runner | Re-run a tag manually; the overview shows no changes. |
| A wrong fixture password fails the job | The job fails with `login failed for <user>`. |
| Pruning keeps 5 tags and drops closed release branches | Check the `visual-snapshots` assets after a branch is deleted. |
| The overview deploys and skips unchanged scheduled runs | A scheduled run without new snapshots skips the deploy steps. |
| `keepalive.yml` resets the 60-day timer | The schedule keeps running past 60 days without commits. If not, switch to a monthly commit. |

Verified locally: comparison against the baseline with the snapshot path
template, diff images when the page height changes, the pixel count, the
`visual-regression/*` import alias, login per user and WebP conversion with GD.
