# Plan: Visual regression overview across projects

## Goal

Show what will visually change on a site when an upcoming release goes out.

For every participating project, each open `release/X.Y.Z` branch is
screenshotted with Playwright and compared with the **previous release tag**
(e.g. `release/1.2.3` against `1.2.2`). A shared overview site on GitHub Pages
lists every project, the comparison, and the changed images.

## Key decisions

| Topic | Decision | Why |
|---|---|---|
| Repo visibility | **Public repos only** | Nothing private can leak, and no read tokens, logins or secrets are needed anywhere. |
| What is compared | `release/X.Y.Z` branch vs. **the highest tag below X.Y.Z** | Tags never change, so the baseline is stable and the comparison means "released vs. upcoming". |
| Test environment | Projects start in CI (docker compose) **with fixture data** | Deterministic content, so diffs reflect code changes, not data changes. |
| Rendering | Playwright runs in a **pinned official Docker image** | Identical fonts and anti-aliasing between runs, so no false diffs. |
| Storage | Zips on a single **`visual-snapshots` pre-release** per project | Not in git history, never expires, one entry in the releases list, doesn't affect "latest release". |
| Retention | **5 newest tag snapshots** + one per open release branch | History of the last 5 releases; nothing builds up over time. |
| Diffing | Done by **Playwright in the project workflow** (`toMatchSnapshot()` against the baseline tag's screenshots) | Playwright's proven comparison (pixelmatch, good anti-aliasing handling); the overview only displays results. |
| Overview hosting | **GitHub Pages**, deployed via Actions | Static, free, no server, no git history growth. |
| Overview build | **Plain PHP + Twig** (standalone libraries, **no Symfony framework**) styled with the **ITK Aarhus design system**; no image diffing, only WebP conversion (GD) | The team's own language and templates; the design system is plain CSS, copied into the repo; with no server, a framework adds nothing. |
| History | Each **tag snapshot is compared with the previous tag** when it's taken, so tag-to-tag history comes for free, each with a stable link | Older diffs can be linked to. Links work while the tag is among the newest 5. |
| Repos | **One shared repo** (`itk-dev/visual-regression`) for tooling and the overview | One place to maintain and document; projects only add specs and a caller workflow. |
| Tooling versions | **Three-number versions** (`1.2.0`), projects pin **exactly**; Dependabot proposes upgrades | The baseline and the release branch are screenshotted with identical tooling, so there are no false diffs. |
| What to screenshot | `pages.json` path list + optional Playwright specs; **full page or a single element**; **anonymous or logged in** as fixture users | Simple pages need no code; interactive states, components and backend pages are still possible. |
| Freshness | Overview rebuilds **every 30 minutes** + manual run (all or one project) | No cross-repo tokens needed. |
| Which projects appear | An explicit list, **`projects.json` in the shared repo** | Someone approves each project via a PR; nothing appears by accident. |

## Components

```
itk-dev/visual-regression   (public)  shared repo: reusable snapshot workflow, snap() helper,
                                    generic spec, results script and the overview site (GitHub Pages)
itk-dev/<project>           (public)  tests/visual/ (pages.json + optional specs) + caller workflow
```

Layout of the shared repo:

```
itk-dev/visual-regression
├─ .github/workflows/snapshot.yml   # reusable workflow used by the projects (versioned)
├─ .github/workflows/site.yml       # builds and deploys the overview to Pages (from main)
├─ snapshot/
│  ├─ snap.ts                       # Playwright helper: screenshot + compare against baseline
│  ├─ results.mjs                   # turns Playwright's JSON report into manifest.json
│  ├─ pages.spec.ts                 # generic spec driven by a project's pages.json
│  ├─ playwright.config.ts          # viewports (desktop, mobile)
│  └─ package.json                  # pins @playwright/test, the same version as the Docker image
├─ site/                            # the overview build (plain PHP + Twig)
│  ├─ composer.json                 # twig/twig, symfony/http-client (standalone component)
│  ├─ bin/build.php                 # entry point: fetch, convert, render
│  ├─ src/                          # small classes: ProjectList, SnapshotFetcher, Renderer
│  ├─ templates/                    # Twig: base, index, comparison, gallery, history
│  └─ public-assets/                # slider.js (old/new slider), site.css and
│                                   # design-system/ (copied ITK Aarhus design system files)
├─ projects.json                    # the projects shown on the overview
├─ examples/                        # copy-ready files for projects (same paths as in a project)
│  ├─ .github/workflows/visual.yml  # caller workflow
│  └─ tests/visual/pages.json       # starter list: frontpage + footer element
└─ README.md                        # onboarding guide for projects
```

### Which projects are shown: `projects.json`

The overview shows exactly the projects listed in `projects.json`, in that order:

```json
{
  "projects": [
    { "repo": "itk-dev/project-a", "name": "Project A" },
    { "repo": "itk-dev/project-b", "name": "Project B" }
  ]
}
```

- Adding or removing a project is a **PR to the shared repo**, so every change is reviewed.
- `name` is the display name. If it's left out, the repo name is used.
- A push to `main` that changes `projects.json` rebuilds the overview straight away.
- The build **skips any listed repo that isn't public** and shows it as
  "skipped (not public)". If a repo is made private later, its images stop
  being published.

### Example files for projects: `examples/`

`examples/` holds the files a project copies, **at the same paths they have
in a project**, so setup is a straight copy:

```bash
cp -r visual-regression/examples/. my-project/
```

| File | Content |
|---|---|
| `examples/.github/workflows/visual.yml` | The caller workflow (see 1.2), pinned to the current tooling version. |
| `examples/tests/visual/pages.json` | A starter list with the frontpage as a full page and the `<footer>` element (see 1.3). |

After copying, a project only adjusts `start-command` (and `base-url` without ITK's Docker setup) in
`visual.yml`, and extends `pages.json` with its own paths.

The release process updates the version in `examples/.github/workflows/visual.yml`
to the new tag, together with `TOOLING_REF` in `snapshot.yml`. That way the
example is always copy-ready with the latest version.

### Versioning the shared repo

- Snapshot tooling releases are tagged with three-number versions: `1.0.0`, `1.1.0`, `2.0.0`.
  - **patch:** fixes that don't affect rendering.
  - **minor:** backwards-compatible features (e.g. a new `pages.json` option).
  - **major:** breaking changes, **or anything that changes rendering or
    comparison** (Playwright upgrade, wait/animation logic, threshold).
- Projects pin an **exact** version (`@1.2.0`). GitHub Actions has no version
  ranges, and an exact pin guarantees that the baseline tag and the release
  branch are screenshotted the same way.
- **Dependabot** (`github-actions` ecosystem) in each project opens a PR when
  a new version is tagged. Merge it right after a project release, so the next
  baseline uses the new version. Or re-snapshot the latest tag manually.
- While only a pilot project exists, the pilot may use `@main`. Tag `1.0.0`
  before the second project joins.
- The overview site (`site.yml`) isn't versioned. It deploys from `main`.

---

## Part 1: Projects

### What a project adds

| | What | Notes |
|---|---|---|
| Required | An entry in `projects.json` in the shared repo | A PR to the shared repo; this is what makes the project appear on the overview. The repo must be public. |
| Required | `.github/workflows/visual.yml` | Copied from the shared repo's `examples/`; adjust `start-command` (see 1.2). |
| Required | `tests/visual/pages.json` | Copied from `examples/` (frontpage + footer); extend with the project's own paths (see 1.3). |
| Existing | An install-with-fixtures task (assumed `task site:install`; it varies between projects) | Already used by other CI tests; passed as `start-command`. |
| Recommended | `visual-regression:screenshots` task in `Taskfile.yml` | Run the screenshots locally exactly as CI does (see 1.4). |
| Recommended | `.vr/` in `.gitignore` | Where the local task fetches the shared tooling. |
| Recommended | `github-actions` entry in `.github/dependabot.yml` | PRs for new tooling versions. |
| Optional | `tests/visual/*.spec.ts` | Custom specs for interactive states. |
| One-time | Manual workflow run for the latest tag | Backfills the first baseline. |

What is **not** added: no Playwright dependency, no images in git (they go
to the `visual-snapshots` pre-release), and no secrets.

### 1.1 Snapshots and naming

All snapshots live as assets on one pre-release with the tag `visual-snapshots`,
which the workflow creates if it's missing.

| Event | Asset | Lifetime |
|---|---|---|
| Push to `release/1.2.3` | `vr--release--1.2.3.zip` | Replaced on every push; deleted when the branch no longer exists |
| Tag `1.2.2` pushed | `vr--tag--1.2.2.zip` | Taken once; the 5 newest tags are kept |

Every snapshot, release branch or tag, is **compared when it's taken**
against its **baseline**: the highest tag below its version that has a
snapshot. `release/1.2.3` is compared with `1.2.2`, and tag `1.2.2` with
`1.2.1`. So each zip carries both the screenshots and the comparison result:

```
screenshots/frontpage--desktop.png              every screenshot of this snapshot
screenshots/frontpage--mobile.png
screenshots/editor--admin-content--desktop.png  logged-in shots are prefixed with the user
...
diffs/frontpage--desktop.png                    diff images, only for changed screenshots
manifest.json                                   results (see below)
```

File names are `<name>--<viewport>.png` for anonymous shots and
`<user>--<name>--<viewport>.png` for logged-in shots. Anonymous names are
unchanged from the flat format, so existing baselines stay valid.

`manifest.json` is generated by `results.mjs` from Playwright's JSON report:

```json
{
  "schema": 1,
  "project": "itk-dev/<repo>",
  "head":     { "ref": "release/1.2.3", "sha": "4c5d6e7", "capturedAt": "2026-12-11T10:00:00Z" },
  "baseline": { "ref": "1.2.2",         "sha": "a1b2c3d", "capturedAt": "2026-11-20T09:12:00Z" },
  "tooling": "1.0.0",
  "playwright": "1.49.1",
  "threshold": 0.2,
  "summary": { "total": 24, "changed": 3, "added": 1, "removed": 0, "unchanged": 20 },
  "shots": [
    { "name": "frontpage", "user": "anonymous", "viewport": "desktop", "status": "changed",
      "diffPercent": 2.41, "diff": "diffs/frontpage--desktop.png" },
    { "name": "admin-content", "user": "editor", "viewport": "desktop", "status": "unchanged" }
  ]
}
```

- `baseline` is `null` when no earlier snapshot exists. All shots are then `added`.
- `diff` is only present when `status` is `changed`.
- `specsFrom` (e.g. `"main"`) is only present when the ref had no
  `tests/visual/` and the default branch's specs were used (see Edge cases).

Rules:

- Only `X.Y.Z` versions count. A leading `v` on tags is stripped, and
  pre-release tags (`1.3.0-rc1`) are ignored.
- The `vr--` prefix ensures pruning never touches anything else.
- **Decided:** the `visual-snapshots` pre-release creates a git tag of the same
  name in each project. That can't be avoided: a release always has a tag, and
  draft releases (which have none) can't be downloaded without a token. The
  caller workflow ignores it (it doesn't match `*.*.*`), but a project's own
  release scripts may not. Onboarding includes checking that they only look at
  version tags, e.g. `git describe --tags --match '[0-9]*'`.
- At most **5 tag zips + one zip per open release branch** per project.

### 1.2 Caller workflow in each project

Copied from `examples/.github/workflows/visual.yml` in the shared repo:

```yaml
# .github/workflows/visual.yml
on:
  push:
    branches: ['release/**']
    tags: ['*.*.*', 'v*.*.*']
  workflow_dispatch:
    inputs:
      ref: { description: 'Branch or tag to snapshot (e.g. 1.2.2 or release/1.2.3)', required: true }

jobs:
  visual:
    uses: itk-dev/visual-regression/.github/workflows/snapshot.yml@1.0.0
    permissions:
      contents: write
    with:
      ref: ${{ inputs.ref || github.ref_name }}
      start-command: task site:install  # the project's existing install-with-fixtures task (also used by other CI tests)
      # base-url: only without ITK's Docker setup (see 1.5)
```

`workflow_dispatch` is used to **backfill** a baseline, e.g. to snapshot the
latest tag the first time a project is set up.

Dependabot config, so tooling upgrades arrive as PRs:

```yaml
# .github/dependabot.yml
version: 2
updates:
  - package-ecosystem: github-actions
    directory: /
    schedule: { interval: weekly }
```

### 1.3 Defining what to screenshot

Everything lives in the project's `tests/visual/`. Two ways, which can be combined:

**a) `pages.json`, a path list (no code)**

The starter file in `examples/tests/visual/pages.json` contains just:

```json
{
  "pages": [
    { "name": "frontpage",        "path": "/" },
    { "name": "frontpage-footer", "path": "/", "selector": "footer" }
  ]
}
```

A project extends it with its own paths, for example:

```json
{
  "pages": [
    { "name": "frontpage",        "path": "/" },
    { "name": "news-list",        "path": "/news" },
    { "name": "article",          "path": "/news/fixture-article-1", "mask": [".published-date"] },
    { "name": "contact",          "path": "/contact", "fullPage": false },
    { "name": "frontpage-header", "path": "/", "selector": "header" },
    { "name": "frontpage-footer", "path": "/", "selector": "footer" }
  ]
}
```

| Field | Meaning | Default |
|---|---|---|
| `name` | Image name; must be unique per project | required |
| `path` | URL path relative to `base-url` (must exist in the fixture data) | required |
| `selector` | Screenshot only this element (`locator.screenshot()`) | whole page |
| `fullPage` | `true` = full scroll height, `false` = visible viewport only | `true` |
| `mask` | Selectors to paint over (dates, carousels, embeds) | none |
| `waitFor` | Selector to wait for before taking the screenshot | none |

The generic `pages.spec.ts` in the shared repo reads this file and takes the screenshots.

**Logged-in pages: `login` and `users`**

To screenshot pages as fixture users (e.g. an editor in the backend), wrap
the pages in a `users` array and describe the login form once:

```json
{
  "login": {
    "path": "/user/login",
    "username": "#edit-name",
    "password": "#edit-pass",
    "submit": "#edit-submit",
    "loggedIn": ".toolbar"
  },
  "users": [
    {
      "user": "anonymous",
      "pages": [
        { "name": "frontpage", "path": "/" },
        { "name": "news-list", "path": "/news" },
        { "name": "article",   "path": "/news/fixture-article-1", "mask": [".published-date"] },
        { "name": "contact",   "path": "/contact", "fullPage": false }
      ]
    },
    {
      "user": "editor",
      "password": "editor-fixture-password",
      "pages": [
        { "name": "admin-content", "path": "/admin/content" },
        { "name": "node-edit",     "path": "/node/1/edit", "mask": [".last-saved"] }
      ]
    }
  ]
}
```

**Drupal is the default.** Every `login` field has a Drupal default, so a
Drupal project can leave out `login` entirely. Other projects (e.g. Symfony)
set the fields they need.

| Field | Meaning | Default (Drupal) |
|---|---|---|
| `login.path` | Path of the login form | `/user/login` |
| `login.username` | Selector for the username field | `#edit-name` |
| `login.password` | Selector for the password field | `#edit-pass` |
| `login.submit` | Selector for the submit button | `#edit-submit` |
| `login.loggedIn` | A selector that only exists after a successful login. If it doesn't appear, the run fails with "login failed for &lt;user&gt;", instead of screenshotting the login page as a "visual change". | `body.user-logged-in` |
| `users[].user` | `anonymous`, or a fixture username | required |
| `users[].username` | The login name when it isn't a valid `user` name, e.g. an e-mail address. `user` is then just the label used in file names. | `users[].user` |
| `users[].password` | The fixture user's password. Required for any user except `anonymous`. | none |
| `users[].pages` | The same page entries as the flat format | required |

How it works:

- **One login per user per run.** A Playwright setup step fills in the login
  form once for each user and saves the session (Playwright's `storageState`).
  All of that user's pages, across all viewports, reuse it.
- **Each user gets a fresh browser context** with its own cookies, like a new
  private window. That's why there's no logout path: switching user means
  switching context, so nothing needs logging out.
- **The flat format still works.** A plain `pages` array with no `users`
  means anonymous, so the starter file in `examples/` stays as it is.
- `login` can be left out for Drupal projects, since the defaults apply.
  The example above spells it out for illustration.

**Logged-in custom specs** use the tooling's extended `test`, which logs in with the session saved for that user:

```ts
import { test } from 'visual-regression/test';
import { snap } from 'visual-regression/snap';

test.use({ vrUser: 'editor' });   // a user defined in pages.json

test('media library dialog', async ({ page }) => {
  await page.goto('/admin/content/media');
  await page.getByRole('button', { name: 'Add media' }).click();
  await snap(page, 'media-dialog');   // saved as editor--media-dialog--<viewport>.png
});
```

**b) Playwright specs (`*.spec.ts`), for interaction**

Use these for logging in, opening menus, form errors, and so on:

```ts
import { test } from '@playwright/test';
import { snap } from 'visual-regression/snap';

test('main menu open', async ({ page }) => {
  await page.goto('/');
  await page.getByRole('button', { name: 'Menu' }).click();
  await snap(page, 'menu-open');
});

test('contact form errors', async ({ page }) => {
  await page.goto('/contact');
  await page.getByRole('button', { name: 'Send' }).click();
  await snap(page, 'contact-errors', { element: 'form' });
});
```

`snap(page, name, { element?, fullPage?, mask? })`:

- disables animations,
- applies masks,
- waits for fonts and network idle,
- takes the screenshot **once** and saves it as `screenshots/<name>--<viewport>.png`
  (or `<user>--<name>--<viewport>.png` when logged in),
- checks whether `baseline/` has an image of that name. **Decided:** if not,
  it skips the comparison and records the shot as `added` (as a test
  annotation that `results.mjs` reads), so nothing depends on how Playwright
  handles missing snapshots,
- otherwise compares that same image with the baseline using
  `expect.soft(buffer).toMatchSnapshot('<name>--<viewport>.png')`.
  - The snapshot path template points at the unpacked baseline folder.
  - `expect.soft` lets all screenshots run even when some differ.

Both ways produce the same file names and results, so the overview treats them identically.

**Guidelines:**

- Use a few **full pages** for overall layout.
- Use **element shots** for shared components (header, footer, menu, cards).
  They're less noisy and keep a stable size.
- Use **specs** for interactive states.
- Use **logged-in users** for the backend pages editors actually work in.
  Expect to `mask` more there: "last login", status reports and cron times change on every run.

**Playwright version:** the shared repo owns it. The workflow copies the
project's `tests/visual/` into the tooling checkout and runs Playwright from
there, so the version pinned in `snapshot/package.json` (and the matching
Docker image) is always used. Projects don't install Playwright for this.

### 1.4 Importing `snap()` and running specs locally

Project specs import from two places:

```ts
import { test } from '@playwright/test';
import { snap } from 'visual-regression/snap';
```

Neither is installed in the project. Both are resolved like this.

**In CI: a path alias in the shared repo.** `snapshot/tsconfig.json` maps the
name to its own files (Playwright honours tsconfig `paths`):

```json
{ "compilerOptions": { "baseUrl": ".", "paths": { "visual-regression/*": ["./*"] } } }
```

The project's specs are copied into `.vr/snapshot/project/`, so
`@playwright/test` resolves from the shared repo's `node_modules`, and
`visual-regression/snap` resolves through the alias.

**Locally: the `visual-regression:screenshots` task.** Each project gets this
one task (copied from the shared repo's README). It takes screenshots of the
site that is **already running**. It doesn't install the site or load
fixtures, so a developer's local data is never touched. For screenshots that
match CI exactly, run the project's normal install-with-fixtures task first.

1. Read the pinned tooling version from `.github/workflows/visual.yml`
   (the `@x.y.z`), so there's a single source of truth.
2. Check out the shared repo at that version into **`.vr/`**, which is gitignored.
3. Copy `tests/visual/` in, and run the **same Playwright container** as CI
   against the locally running site.
   - Linux: `--network host`.
   - macOS/Windows: `BASE_URL=http://host.docker.internal:<port>`.
4. The screenshots land in `.vr/snapshot/screenshots/` for inspection.
   Nothing is uploaded.
5. Optionally, `task visual-regression:screenshots BASELINE=1.2.2` downloads
   that tag's snapshot from the project's public `visual-snapshots`
   pre-release and compares against it, producing the same diffs as CI.
   Without `BASELINE`, no comparison is made.

```yaml
# Taskfile.yml (sketch)
tasks:
  visual-regression:screenshots:
    desc: Take visual regression screenshots of the running site (same tooling and browser as CI)
    vars:
      VR_VERSION:
        sh: grep -oE 'snapshot\.yml@[^[:space:]]+' .github/workflows/visual.yml | cut -d@ -f2
    cmds:
      - rm -rf .vr && git clone --quiet --depth 1 --branch {{.VR_VERSION}} https://github.com/itk-dev/visual-regression .vr
      - .vr/snapshot/run.sh     # the same screenshot script CI runs; versioned with the tooling
```

Why this approach and not an npm package:

- **One version:** the workflow tag is the only version. There's no package to
  publish and keep in step with it.
- **Identical screenshots** locally and in CI: same container, same tooling version.
- **Only needed for custom specs:** projects using just `pages.json` need no
  imports and can still use `visual-regression:screenshots` to preview.

### 1.5 Reusable workflow: `snapshot.yml`

Inputs:

- `ref`
- `start-command`, default `task site:install`. Projects vary, so each
  project's `visual.yml` sets it explicitly.
- `base-url`, optional. **Decided:** when it's left out, the address is found
  after the start command with `docker compose port nginx 8080`: ITK's Docker
  setups publish nginx's port 8080 on a random host port, and Traefik doesn't
  run in CI. Without an `nginx` service the job fails and asks for `base-url`.

The Playwright version is fixed by the tooling version.

Steps:

1. **Resolve the ref** into a kind and version. The ref is passed via `env`,
   never inlined in a script, and validated against `^[0-9]+\.[0-9]+\.[0-9]+$`.
   - `release/1.2.3` → `release`, `1.2.3`
   - `1.2.2` or `v1.2.2` → `tag`, `1.2.2`
   - Anything else → skip.
2. **Check out** that ref, plus the shared repo into `.vr/` **at the same
   version as the workflow**. A reusable workflow can't reliably see its own
   ref, so the release process writes the version into `snapshot.yml` as a
   constant (`TOOLING_REF: 1.0.0`) before tagging.
3. **Fetch the baseline.** Find the highest `vr--tag--*` asset in
   `visual-snapshots` with a version below this one, and unpack its
   `screenshots/` into `baseline/`. If there is none, continue without one:
   every shot becomes `added`.
4. **Start the site** with fixtures, using `start-command`: the project's
   existing install task, the same one its other CI tests use. The job sets
   `COMPOSE_USER: runner`, as ITK's Drupal `site.yaml` template does, so the
   PHP container of ITK's Docker setups can write to the checkout.
5. **Take screenshots and compare** by running `.vr/snapshot/run.sh`, the same
   script `visual-regression:screenshots` runs locally. It:
   - copies `tests/visual/` into `.vr/snapshot/project/`,
   - runs Playwright from `.vr/snapshot` in
     `mcr.microsoft.com/playwright:v<version>-noble` with `--network host`,
     with the JSON reporter enabled,
   - runs the generic `pages.spec.ts` (if `pages.json` exists) plus the
     project's own specs, each `snap()` comparing against `baseline/`,
   - runs `results.mjs`, which reads the JSON report and classifies each shot:

     | Playwright result | Status |
     |---|---|
     | Passed | `unchanged` |
     | Image mismatch | `changed`: the diff % is taken from the reported pixel count, and Playwright's `*-diff.png` is copied to `diffs/` |
     | No baseline image (recorded by `snap()`) | `added` |
     | Baseline image with no matching screenshot (found by comparing the `baseline/` and `screenshots/` listings) | `removed` |
     | Login failed (`login.loggedIn` not found after submitting) | **The job fails** with "login failed for &lt;user&gt;". |
     | Any other error (navigation failed, selector not found) | **The job fails.** A broken spec must not look like a visual change. |

   Steps 6–8 (zip, upload, prune) happen only in CI.
6. **Zip** `screenshots/`, `diffs/` and `manifest.json` as `vr--<kind>--<version>.zip`.
7. **Upload** to the `visual-snapshots` pre-release. Create it first if it
   doesn't exist, then upload. **Decided:** two runs for different refs may
   both try to create it, so creating must tolerate "already exists":

   ```bash
   gh release view visual-snapshots >/dev/null 2>&1 \
     || gh release create visual-snapshots --prerelease --title 'Visual snapshots' --notes '' \
     || true
   gh release upload visual-snapshots "$zip" --clobber
   ```
8. **Prune:**
   - Tag zips: sort by version (`sort -V`), keep the newest 5, delete the rest.
   - Release zips: delete those whose `release/X.Y.Z` branch no longer exists
     (checked with `git ls-remote --heads origin 'release/*'`).

```yaml
- name: Prune
  run: |
    assets=$(gh release view visual-snapshots --json assets --jq '.assets[].name' | grep '^vr--' || true)

    # keep the 5 newest tag snapshots
    echo "$assets" | grep '^vr--tag--' | sed 's/^vr--tag--//; s/\.zip$//' \
      | sort -V | head -n -5 \
      | while read -r v; do gh release delete-asset visual-snapshots "vr--tag--$v.zip" -y || true; done

    # drop snapshots of release branches that are gone
    open=$(git ls-remote --heads origin 'release/*' | sed 's#.*refs/heads/release/##')
    echo "$assets" | grep '^vr--release--' | sed 's/^vr--release--//; s/\.zip$//' \
      | while read -r v; do
          grep -qx "$v" <<<"$open" || gh release delete-asset visual-snapshots "vr--release--$v.zip" -y || true
        done
```

Notes:

- `concurrency: visual-${{ inputs.ref }}` stops two runs for the same ref from overlapping.
- Assets uploaded with `GITHUB_TOKEN` don't trigger other workflows, so there are no loops.
- **Results are fixed when the snapshot is taken.** A threshold change in a
  new tooling version only affects new runs. Re-run a ref manually to
  refresh its comparison.
- If a baseline tag is re-snapshotted (e.g. after a tooling upgrade), an open
  release branch picks up the new baseline on its next push or manual run.

---

## Part 2: Overview site (`site.yml` in `itk-dev/visual-regression`)

### 2.1 Workflow

```yaml
on:
  schedule: [{ cron: '*/30 * * * *' }]
  push:
    branches: [main]
    paths: ['projects.json', 'site/**']   # list or site code changed → rebuild now
  workflow_dispatch:
    inputs:
      project: { description: 'owner/repo to refresh (empty = all)', required: false }

permissions: { contents: read, pages: write, id-token: write }
concurrency: { group: pages, cancel-in-progress: false }
```

Setup steps: check out the repo and run `composer install` in `site/`. Then
`php site/bin/build.php [--project=owner/repo]` does the rest. **Decided:**
PHP runs in ITK's `itkdev/php8.3-fpm` image through a `phpfpm` service in
`docker-compose.yml` (with `COMPOSE_USER: runner`, as in the Drupal
`site.yaml` template from `itk-dev/devops_itkdev-docker`), not
`shivammathur/setup-php`. It's the same image locally and in CI, and it has GD
with WebP.

Build steps (in `build.php`):

1. **Read `projects.json`** (or only the project given as input on a manual
   run). Check each repo with `gh repo view <repo> --json visibility`, and skip
   any that aren't public.
2. **List snapshots** per project:
   `gh release view visual-snapshots --repo <repo> --json assets`
   gives the names and `updatedAt`.
3. **Collect the comparisons.** Each zip already holds one, so nothing is diffed here:
   - **Current:** each `vr--release--X.Y.Z.zip`.
   - **History:** each `vr--tag--X.Y.Z.zip` (that tag vs. the previous tag).
4. **Process each zip, using the cache.** `site/var/cache/` is restored with
   `actions/cache` (key per run, `restore-keys` falls back to the most recent
   run). Each zip is stored under `repo + asset name + updatedAt`.
   - Already in the cache: reuse it. Tag zips never change, so each is
     processed only once.
   - Missing:
     - Download and unpack the zip, and read its `manifest.json`.
     - Convert the images to **WebP** with GD.
   - The **old** images for a comparison page come from the baseline's own
     zip (its `screenshots/`).
   - The cache is only an optimisation. The build is stateless and can
     recreate everything from the projects' assets.
5. **Render the Twig templates** to static HTML (see 2.2). Copy in
   `site/public-assets/`, which holds the design system's `tokens.css`,
   `components.css` and emblems. **Decided:** these files are copied into the
   repo from a design system release (version noted in
   `design-system/README.md`), not installed with Composer; updating is a
   manual copy. Publish all
   manifests as JSON too.
6. **Skip the deploy** on scheduled runs where no asset changed. **Decided:**
   a push or manual run always deploys, since a push may change only
   `site/**` or `projects.json`. Deploy with `actions/upload-pages-artifact`
   and `actions/deploy-pages`. There's no `gh-pages` branch, so the repo
   doesn't grow.

The manifest format is defined in 1.1. It's produced by the project workflow and only read here.

### 2.2 Pages

All pages are Twig templates using the design system's `.itkaarhus-*` classes:

- a table for the project list,
- tags and status for changed/new/removed,
- cards for screenshots,
- breadcrumb for navigation.

Light/dark theme support comes from the design system (`data-theme="auto"`).

URL scheme (static files, so every comparison has a stable link):

```
/                                        index
/<project>/                              project page: current comparison + history list
/<project>/release-1.2.3...1.2.2/        current: open release branch vs previous tag
/<project>/1.2.2...1.2.1/                history: tag vs previous tag
/<project>/1.2.2/                        gallery of one tag snapshot
/<project>/release-1.2.3/                gallery of one release branch snapshot
```

**Index** has one row per open release branch:

| Project | Release | Compared with | Captured | Screenshots | Changes | Refresh |
|---|---|---|---|---|---|---|
| itk-foo | release/1.2.3 | 1.2.2 | 2026-12-11 10:00 | 24 → | **3 changed**, 1 new → | ↻ |
| itk-bar | (no open release) | latest: 3.0.1 | 2026-11-02 | 18 → | – | ↻ |

- **Screenshots →** a gallery of all images for the release branch.
- **Changes →** only the changed, new and removed images. Changed ones are
  shown as old / new / diff, with a slider.
- Images are **grouped by user** (anonymous first), with a user filter when
  a project has logged-in shots.
- **Project page** lists the current comparison and the **history**: one row
  per tag-to-tag comparison with version, date and changes, each linking to
  its comparison page.
- **History links work while the tag is kept** (the newest 5). When a
  project prunes a tag, the page for that comparison disappears on the next
  build. For the oldest kept tag, the baseline zip may already be pruned. Its
  page then shows new images and diffs, but no old images. Permanent links would need a hosted app with its own storage, which
  is out of scope for now.
- **↻** links to the overview workflow's *Run workflow* page in GitHub Actions,
  with a note to enter the project name. Only people with write access to the
  shared repo can run it.

---

## Security checklist

- [ ] Only repos listed in `projects.json` are shown. Changes to the list go
      through a reviewed PR, and the build skips listed repos that aren't public.
- [ ] Fixture data is fake: no real names, emails, addresses or internal URLs.
- [ ] Logged-in pages are screenshotted only as **fixture users**, on fixture content.
- [ ] **Fixture users never exist on any reachable environment** (production,
      staging, test servers). Their passwords are public: they're in
      `pages.json` and in the fixtures of a public repo. If an environment
      reachable from the internet is ever installed with fixtures, those
      credentials are a way in.
- [ ] Backend screenshots are public on Pages. Leave out or mask anything
      revealing module or bundle versions, server paths or configuration
      (status reports, "available updates" and similar pages).
- [ ] If a project ever needs credentials that aren't fixture data, don't put
      them in `pages.json`. A later option is an environment variable
      reference (`"password": "env:VR_EDITOR_PASSWORD"`) backed by a project
      secret. It's out of scope for now, because it brings back secrets.
- [ ] Project workflows trigger only on pushes to `release/**`, version tags and
      `workflow_dispatch`. Never on `pull_request_target` or fork PRs.
- [ ] Ref names reach scripts via `env` and are validated against the version regex
      (no `${{ }}` inside `run:` blocks).
- [ ] Only the snapshot job gets `contents: write`, and it gets no other secrets.
- [ ] Actions are referenced by version tag (e.g. `actions/checkout@v7`), as
      in ITK's other workflows; not by commit SHA. Projects pin the shared
      workflow to an exact version, never `@main` (except during the pilot).
- [ ] Only trusted maintainers can push tags to the shared repo, since a tag is
      what projects run with write access.
- [ ] Workflows never print env vars or config dumps, since CI logs are public.

## Cost and limits

- **Cost: none.** Standard GitHub-hosted runners are free and unlimited for
  public repos, scheduled runs included. Pages is free.
- **Release assets:** 2 GB per file, 1000 per release. We use about 5–8 per project.
- **Pages:** 1 GB site size and a soft limit of about 100 GB/month bandwidth.
  History pages multiply the image count by up to 5. Mitigated by WebP and by
  keeping diff images for changed pages only. The site
  is public, which is fine here.
- **Actions cache:** 10 GB per repo, oldest evicted first. That's harmless,
  because the build is stateless.
- **Scheduled workflows are disabled after 60 days without repo activity** in
  public repos. The shared repo needs a keep-alive (e.g. a small monthly
  automated commit) or a periodic manual check.
- **Scheduled runs can start several minutes late** when GitHub is busy.

## Edge cases

- **No baseline yet:** tags created before setup have no snapshot. Backfill
  the latest tag with `workflow_dispatch`. Until then, every shot is `added`.
- **Baseline tag without a snapshot:** the nearest lower tag that has one is
  used instead. The manifest records which one, and the overview shows it.
- **The tag lacks `tests/visual/`:** **Decided:** when backfilling a tag
  created before the specs existed, the workflow uses the default branch's
  `tests/visual/` and records it as `specsFrom` in the manifest. A ref that
  has its own `tests/visual/` always uses that, so pages added later still
  show as `added`.
- **Major jumps:** `release/2.0.0` compares against the highest 1.x tag automatically.
- **Hotfix tags** (e.g. `1.2.3` tagged from a hotfix branch) are just tags and fit in naturally.
- **Several open release branches:** each gets its own row.
- **Specs change between versions:** new pages show as `added` and dropped
  pages as `removed`, which is the correct signal.

## Rejected alternatives

These were considered and rejected. Don't reintroduce them without asking the user.

| Rejected | Why |
|---|---|
| Private repos | They need read tokens, a login on the overview and a hosted app. Public-only removes all of that. |
| Comparing against `main` | `main` moves. Tags are fixed, so "previous tag vs. release branch" is stable and means "released vs. upcoming". |
| Snapshotting `main` on every push | Not needed for the release comparison. It's listed as a possible later extension. |
| Committing images to a branch (`gh-pages`, an orphan branch) | It grows git history. |
| Workflow artifacts as storage | They expire (90 days at most) and always need a token to download. |
| Assets on each project's real GitHub Releases | It clutters release pages, and branches have no releases. One `visual-snapshots` pre-release is used instead. |
| Individual PNG assets instead of zips | Dozens of files per release. Zips keep it to one asset per snapshot. |
| Diffing in the overview (Imagick, GD loops, Node) | Playwright already diffs well (pixelmatch). Doing it in the project keeps the overview free of image processing. |
| The design system as a Composer dependency (VCS repo) | Only a few CSS and SVG files are used. Copying them keeps the build free of a GitHub-hosted package; updates are a manual copy. |
| Symfony for the overview | There's no server, so a framework adds nothing. Plain PHP + Twig is enough. |
| A hosted overview app (Symfony on a server) | Needs hosting, operations, auth and secrets. It's only worth it for permanent links or private repos, which are out of scope. |
| Node/JS templates for the overview | The team prefers PHP + Twig. |
| A separate tooling repo | One shared repo is simpler to maintain and document. |
| `@main` or moving major tags (`@1`) for the tooling | Screenshots must use identical tooling for baseline and head. Exact pins plus Dependabot (only the pilot may use `@main`). |
| An npm package for `snap()` | A second version to keep in step with the workflow tag. A tsconfig path alias plus a local task are used instead. |
| Discovering projects by repo topic | The user wants an explicit, reviewed list: `projects.json`. |
| Instant overview refresh via `repository_dispatch` | Needs a token in every project. The 30-minute schedule and a manual run are enough. |
| `logout_path` in `pages.json` | Each user gets its own browser context, so logging out is never needed. |
| A separate `ci:up` task, or letting the local task install the site | Projects already have an install-with-fixtures task, and installing would wipe a developer's local data. |
| Secrets for non-fixture passwords | Out of scope. It's noted as a possible later option (`env:` references). |
| A `tests/visual/tsconfig.json` in projects for editor support | Editor convenience only; it doesn't affect running. Not worth an extra file per project. |

## For the implementer

This plan was written in a long design conversation. Everything needed is in
this file. Treat **decisions as final** and **open questions as open**.

**Scope: build the whole set, milestones 1–8, in order,** in the
`itk-dev/visual-regression` repo. Commit per milestone. Milestones 2 and 8
involve real projects. Build everything they need (example files, README)
and leave the actual pilot and rollout in real project repos to the user.

**Testing is done manually by the user,** using the files in `examples/` in
a real project. Don't build a self-test project or test workflow in the
shared repo. Make sure `examples/` and the README are complete enough to
follow without help.

**Verify these assumptions early.** They were reasoned about but never tested.
Build so that each one is easy to check during the user's manual test, and
point them out in the README. If one fails, apply the fallback and note it in
this file.

| Assumption | Fallback | Status (Playwright 1.65.2, tested locally 2026-12-12) |
|---|---|---|
| `expect.soft(buffer).toMatchSnapshot()` with a custom `snapshotPathTemplate` compares against the unpacked baseline, and writes `*-diff.png` on mismatch | Compare in `results.mjs` with `pixelmatch` directly | Holds. `snap()` reads the diff from the test's attachments. |
| Playwright gives a usable result when page heights differ | Pad the images and diff with `pixelmatch` in `results.mjs` | Holds: the diff has the larger size, with both overlaid. |
| The differing pixel count can be read reliably from Playwright's result | Recount from the diff image | Holds ("N pixels (ratio …)"). The ratio is rounded to 2 decimals, so `results.mjs` divides the count by the image size instead. |
| Playwright honours the tsconfig `paths` alias for specs copied into `.vr/snapshot/project/` | Copy specs to a fixed path and import `snap` relatively | Holds. |
| A reusable workflow can check out its own files at the right version via the `TOOLING_REF` constant | Pass the version as an input that must match the `uses:` ref | Only testable on GitHub; check during the pilot. |
| `setup-php` provides GD with WebP support | Use the `imagick` extension only for conversion, or serve PNG | No longer applies: the build runs in `itkdev/php8.3-fpm`, whose GD has WebP (tested). Images over 16383 px are kept as PNG (a WebP limit). |

**Defaults for open questions,** to use until the user decides otherwise:

- Accept tags both with and without `v`.
- Viewports: `desktop` 1280×800 and `mobile` 375×667.
- Use Playwright's default per-pixel `threshold` (0.2). A shot is `changed`
  if any pixel differs after that.
- History: the 5 newest tags.
- Drupal is the default project type: Drupal login defaults, and
  `task site:install` as the default `start-command`.

## Milestones

1. **Shared repo + tooling MVP:**
   - Create `itk-dev/visual-regression`.
   - Write `snap.ts` (screenshot + `toMatchSnapshot`), the generic
     `pages.spec.ts`, `results.mjs` and `snapshot.yml` (resolve, fetch
     baseline, screenshot and compare, zip, upload), without pruning.
   - Login support: the setup step that logs in each user from `pages.json`
     and saves the session, the extended `test` with `vrUser`, and
     user-prefixed file names.
   - Add `examples/.github/workflows/visual.yml` and `examples/tests/visual/pages.json`.
   - Add the tsconfig alias and the shared `run.sh` screenshot script (used by
     CI and locally). Verify that a custom spec runs both in CI and locally
     (Linux and macOS).
2. **Pilot project** (using `@main`):
   - Copy `examples/` into the project, point `start-command` at the existing
     install-with-fixtures task, and add the `visual-regression:screenshots` task.
   - Backfill the latest tag, then open a release branch.
   - Check how Playwright handles a **page height change** (see open questions).
   - Test **login** against the pilot's fixture users:
     - the `users` format and one login per user,
     - a deliberately wrong password must fail the job with "login failed",
     - masks for changing backend details.
3. **Stabilise:** tune masks, waits and the threshold. Snapshotting the same
   ref twice must give 0% diff.
4. **Pruning:** keep 5 tags and remove snapshots of closed release branches.
   Check that only `vr--*` assets are touched.
5. **Overview MVP** (`site.yml` + `site/`):
   - The PHP + Twig build with the design system.
   - Reading the manifests, WebP conversion.
   - Index and current-comparison pages, deployed to Pages.
6. **First release:** tag `1.0.0` (updating the version in
   `examples/.github/workflows/visual.yml`), move the pilot to `@1.0.0`, and add Dependabot.
7. **Overview polish:**
   - History pages (tag-to-tag).
   - Caching and skipping unchanged deploys.
   - The slider view.
   - The keep-alive for the schedule.
8. **Roll out:** write an onboarding README:
   - copy `examples/`,
   - adjust `start-command` (and `base-url` if needed) and `pages.json`,
   - add a `projects.json` entry,
   - optional specs, the `visual-regression:screenshots` task, `.vr/` in
     `.gitignore`, Dependabot,
   - a fixtures checklist,
   - a check that the project's release scripts ignore the
     `visual-snapshots` tag (see 1.1).

   Then add more projects.

## Open questions

- **Tag format:** are tags `1.2.3` or `v1.2.3` across projects? Both are
  supported, but consistency helps.
- **Branch naming:** is `release/X.Y.Z` used consistently across all projects?
- **Diff threshold** and what counts as "changed" (e.g. > 0.1% of pixels).
- **Page height changes:** when a page gets taller or shorter, Playwright
  reports a size mismatch. Does it still produce a usable diff image? If not,
  `results.mjs` pads the two images and diffs them itself with `pixelmatch`
  (the library Playwright uses internally, added as a small dependency in
  `snapshot/package.json`). The ImageMagick command line is the other fallback.
- **Diff %:** Playwright reports the differing pixel count in its error
  message. Is parsing it robust across Playwright versions, or should
  `results.mjs` recount from the diff image?
- **History window:** are 5 tags enough, or should projects keep more (e.g. 10)?
- **Viewports:** are `desktop` (1280) and `mobile` (375) enough, or should
  `pages.json` allow per-project viewports?
- **Snapshots on `main`/`develop`:** not needed for the release comparison, but
  could be added later for "what changed since the last release" on day-to-day work.
