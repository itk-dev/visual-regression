# itk-dev/visual-regression

Build according to `plan.md`. Decisions in it are final; open questions stay
open until the user decides. Don't reintroduce anything listed under
"Rejected alternatives" without asking.

- `snapshot/` runs inside each project's workflow (and locally via `run.sh`).
  Projects use it from `main` (there are no tooling versions), so a merge
  reaches every project at its next run. Anything that changes rendering or
  comparison (Playwright, threshold) is flagged on comparisons with older
  baselines; see "Tooling updates" in the README.
- `site/` builds the overview (plain PHP + Twig, no framework) and deploys
  from `main`.
- No self-test project in this repo. Testing happens manually in a real
  project using `examples/`.
