# itk-dev/visual-regression

Build according to `plan.md`. Decisions in it are final; open questions stay
open until the user decides. Don't reintroduce anything listed under
"Rejected alternatives" without asking.

- `snapshot/` runs inside each project's workflow (and locally via `run.sh`).
  It is versioned with the tag projects pin, so anything that changes
  rendering or comparison is a major version.
- `site/` builds the overview (plain PHP + Twig, no framework) and deploys
  from `main`.
- Releases: `scripts/release.sh X.Y.Z` (see README).
- No self-test project in this repo. Testing happens manually in a real
  project using `examples/`.
