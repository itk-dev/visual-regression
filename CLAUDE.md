# itk-dev/visual-regression

See README.md for how the overview works, and project-example/README.md for
how a project takes its screenshots.

- `project-example/` holds the files a project copies, at the paths they have
  in a project. It's plain Playwright with no library of ours: projects own
  their copy, so a change here only reaches projects that copy it again.
  Committing the screenshots and the CI check are optional for a project.
- `site/` builds the overview (plain PHP + Twig, no framework) by reading
  `tests/visual/snapshots/` of the projects in `projects.json` with git, and
  deploys from `main`. There's no manifest: versions come from branch and tag
  names, and a screenshot's status from comparing blob ids between refs.
  The conventions it relies on are in project-example/README.md#conventions;
  changing them means changing both.
- No self-test project in this repo. Testing happens manually in a real
  project using `project-example/`, and the overview with `--local`.
