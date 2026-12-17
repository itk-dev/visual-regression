# Visual regression

Shows what visually changes on a site from one release to the next.

Projects screenshot their site with plain [Playwright](https://playwright.dev)
and commit the screenshots in `tests/visual/snapshots/`, next to the code.
This repo has two parts:

- [`project-example/`](project-example/): the files a project copies to take
  the screenshots, with a README on setting it up and using it. Committing the
  screenshots and the CI check are optional for a project.
- `site/`: the overview on GitHub Pages. It reads the committed screenshots
  of the projects in [`projects.json`](projects.json) with git and shows, per
  release, what changed since the release before it, with old, new and diff
  images.

**Only the projects listed in `projects.json` are shown.** The overview reads
nothing else. Adding or removing a project is a reviewed PR to
`projects.json`:

```json
{ "projects": [{ "repo": "itk-dev/my-project", "name": "My project" }] }
```

`name` is optional (the repo name is used). Only **public repos** can be
listed: the overview reads them with git, without credentials, so a repo that
isn't public shows as an error and nothing of it is published.

## What the overview reads

For each project it reads `tests/visual/snapshots/` from:

- each `release/X.Y.Z` branch: an open release, compared with the highest
  `X.Y.Z` (or `vX.Y.Z`) tag below it. A release branch without screenshots
  is listed as such;
- the newest 6 version tags, each compared with the tag before it;
- the default branch, compared with the newest tag: what's not released yet.

The screenshots must follow the conventions in the
[example's README](project-example/README.md#conventions): one flat folder
of `[user--]name--viewport.png` files, and the Playwright version in
`tests/visual/package.json`.

| Status | Meaning |
|---|---|
| `changed` | The file differs from the earlier release's. Playwright only rewrites a screenshot that differs beyond its threshold, so a different file is a visual change. The overview shows old, new (with a slider) and a diff image. |
| `added` | Not in the earlier release. |
| `removed` | In the earlier release, but not any more. |
| `unchanged` | The same file. |

When the two releases' Playwright versions differ, the comparison warns that
changes may come from the browser rather than the site.

## Updating the overview

The overview rebuilds every 30 minutes, and on every push to `main` that
changes it. To update it straight away, run its workflow, optionally
converting one project's images again:

```sh
gh workflow run site.yml --repo itk-dev/visual-regression
gh workflow run site.yml --repo itk-dev/visual-regression -f project=itk-dev/my-project
```

Images are converted to WebP and cached by their git blob id, and diffs by
the pair of blob ids, so an unchanged screenshot is converted once, however
many releases hold it.

## Building it locally

The build runs in ITK's PHP image, as in CI:

```sh
docker compose run --rm phpfpm composer install --working-dir=site
docker compose run --rm phpfpm php site/bin/build.php
```

The site is written to `site/build/`. To preview with local clones instead of
GitHub, put them in `<dir>/<owner>/<repo>` and add `--local=<dir>`.
