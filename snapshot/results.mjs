// Turns Playwright's JSON report into manifest.json and diffs/.
// Exits non-zero on anything that isn't a visual change (navigation errors,
// missing selectors, failed logins), so a broken spec never looks like one.

import fs from 'node:fs';
import path from 'node:path';

/** The tooling's directory, where report.json, screenshots/ and previous/ are. */
const dir = import.meta.dirname;

/** The user name for pages taken without logging in. */
const ANONYMOUS = 'anonymous';

/**
 * Reads a JSON file in the tooling's directory.
 *
 * @param {string} file - path relative to the tooling's directory
 * @returns {any} the parsed JSON
 * @throws {Error} if the file is missing or isn't valid JSON
 */
const readJson = (file) => JSON.parse(fs.readFileSync(path.join(dir, file), 'utf8'));

/**
 * Removes terminal colour codes, which Playwright puts in its messages.
 *
 * @param {string} [text] - the text to clean
 * @returns {string} the text without colour codes
 */
const stripAnsi = (text = '') => text.replace(/\u001b\[[0-9;]*m/g, '');

/**
 * The first line of an error message, without colour codes.
 *
 * @param {string} text - the message
 * @returns {string} its first line
 */
const firstLine = (text) => stripAnsi(text).trim().split('\n')[0];

/**
 * Whether a reported error is the comparison error snap() recorded. The
 * reporter appends a code frame and stack to the message snap() recorded.
 *
 * @param {string} recorded - the message from snap()'s annotation
 * @param {string} reported - the message from the JSON report
 * @returns {boolean} true if they are the same error
 */
const sameError = (recorded, reported) => stripAnsi(reported).startsWith(stripAnsi(recorded).trim());

/**
 * The PNG files in a subdirectory of the tooling's directory.
 *
 * @param {string} sub - the subdirectory, e.g. "previous"
 * @returns {string[]} the file names; empty if the directory doesn't exist
 */
const listPngs = (sub) =>
  fs.existsSync(path.join(dir, sub)) ? fs.readdirSync(path.join(dir, sub)).filter((f) => f.endsWith('.png')) : [];

if (!fs.existsSync(path.join(dir, 'report.json'))) {
  console.error('results: report.json is missing, Playwright did not run');
  process.exit(1);
}

/** Playwright's JSON report of the run. */
const report = readJson('report.json');

/** Everything that fails the job, starting with errors outside any test (e.g. an invalid pages.json). */
const failures = (report.errors ?? []).map((error) => error.message);

/** @type {import('./snap').ShotRecord[]} Every shot snap() recorded, across all tests. */
const shots = [];

/**
 * Collects the shots and the real errors from a report suite and its
 * children into `shots` and `failures`.
 *
 * @param {any} suite - a suite from the JSON report
 * @param {string[]} titles - the titles of the enclosing suites, for messages
 */
function visit(suite, titles) {
  for (const spec of suite.specs ?? []) {
    for (const t of spec.tests ?? []) {
      const result = t.results?.at(-1);
      if (!result) {
        continue;
      }
      const title = [t.projectName, ...titles, spec.title].filter(Boolean).join(' › ');
      const records = (result.annotations ?? t.annotations ?? [])
        .filter((a) => a.type === 'vr-shot')
        .map((a) => JSON.parse(a.description));
      shots.push(...records);

      if (['failed', 'timedOut', 'interrupted'].includes(result.status)) {
        // A failed comparison is a change, not an error; anything else is.
        const comparisonErrors = records.map((r) => r.error).filter(Boolean);
        const errors = (result.errors ?? []).filter((e) => !comparisonErrors.some((c) => sameError(c, e.message)));
        if (errors.length === 0 && comparisonErrors.length === 0) {
          errors.push({ message: `test ${result.status}` });
        }
        failures.push(...errors.map((e) => `${title}: ${firstLine(e.message)}`));
      }
    }
  }
  for (const child of suite.suites ?? []) {
    visit(child, [...titles, child.title]);
  }
}
for (const suite of report.suites ?? []) {
  // Top-level suites are spec files; their titles are just noise here.
  visit(suite, []);
}

/** @type {Set<string>} The file names taken this run, to find duplicates and removed shots. */
const files = new Set();
for (const shot of shots) {
  if (files.has(shot.file)) {
    failures.push(`screenshot name used twice: ${shot.file}`);
  }
  files.add(shot.file);
}

if (failures.length > 0) {
  console.error(`\nVisual regression run failed:\n${failures.map((f) => `  - ${f}`).join('\n')}`);
  process.exit(1);
}

fs.rmSync(path.join(dir, 'diffs'), { recursive: true, force: true });
fs.mkdirSync(path.join(dir, 'diffs'));

/** The manifest's shots, with their status; changed shots get their diff image copied to diffs/. */
const entries = shots.map((shot) => {
  const entry = { name: shot.name, user: shot.user, viewport: shot.viewport, file: shot.file };
  if (shot.status === 'added') {
    return { ...entry, status: 'added' };
  }
  if (!shot.error) {
    // The previous release's file is kept, so git stores an unchanged screenshot only once.
    fs.copyFileSync(path.join(dir, 'previous', shot.file), path.join(dir, 'screenshots', shot.file));
    return { ...entry, status: 'unchanged' };
  }
  const changed = { ...entry, status: 'changed', diffPercent: diffPercent(shot) };
  if (shot.diff && fs.existsSync(shot.diff)) {
    changed.diff = `diffs/${shot.file}`;
    fs.copyFileSync(shot.diff, path.join(dir, changed.diff));
  }
  return changed;
});

// Previous images nobody took this time: the page was dropped from the specs.
for (const file of listPngs('previous')) {
  if (!files.has(file)) {
    entries.push({ ...parseFile(file), file, status: 'removed' });
  }
}

entries.sort(
  (a, b) =>
    (a.user === ANONYMOUS ? 0 : 1) - (b.user === ANONYMOUS ? 0 : 1) ||
    a.user.localeCompare(b.user) ||
    a.name.localeCompare(b.name) ||
    a.viewport.localeCompare(b.viewport),
);

/**
 * The number of shots with a status.
 *
 * @param {string} status - "changed", "added", "removed" or "unchanged"
 * @returns {number} how many entries have it
 */
const count = (status) => entries.filter((e) => e.status === status).length;

/** The previous release's manifest, or null for the first release. */
const previousManifest = fs.existsSync(path.join(dir, 'previous-manifest.json')) ? readJson('previous-manifest.json') : null;

/** The Playwright version this run used. */
const playwrightVersion = readJson('node_modules/@playwright/test/package.json').version;

/** The per-pixel threshold this run used. */
const threshold = readJson('package.json').visualRegression.threshold;

/** The CPU architecture the browser ran on; "x64" unless VR_PLATFORM was changed. */
const arch = process.arch;

/** manifest.json, as read by the check and the overview (schema 2). */
const manifest = {
  schema: 2,
  project: process.env.VR_PROJECT ?? '',
  head: {
    version: process.env.VR_VERSION ?? '',
    ref: process.env.VR_REF ?? '',
    sha: process.env.VR_SHA ?? '',
    capturedAt: new Date().toISOString().replace(/\.\d{3}Z$/, 'Z'),
  },
  // The previous release's tooling is kept, so a comparison across a tooling change can be flagged.
  previous: previousManifest
    ? {
        ...previousManifest.head,
        playwright: previousManifest.playwright,
        threshold: previousManifest.threshold,
        arch: previousManifest.arch,
      }
    : null,
  tooling: process.env.VR_TOOLING ?? 'dev',
  playwright: playwrightVersion,
  threshold,
  arch,
  summary: {
    total: entries.filter((e) => e.status !== 'removed').length,
    changed: count('changed'),
    added: count('added'),
    removed: count('removed'),
    unchanged: count('unchanged'),
  },
  shots: entries,
};
fs.writeFileSync(path.join(dir, 'manifest.json'), `${JSON.stringify(manifest, null, 2)}\n`);

/** The counts per status, for the summary printed below. */
const { summary } = manifest;
console.log(
  `\n${summary.total} screenshots: ${summary.changed} changed, ${summary.added} added, ` +
    `${summary.removed} removed, ${summary.unchanged} unchanged` +
    (manifest.previous ? ` (compared with ${manifest.previous.version})` : ' (no previous release)'),
);
for (const e of entries.filter((e) => e.status !== 'unchanged')) {
  console.log(`  ${e.status.padEnd(8)} ${e.file}${e.diffPercent !== undefined ? ` (${e.diffPercent}%)` : ''}`);
}

// After a Playwright upgrade, a new threshold or on another CPU architecture,
// most shots differ from the previous release's.
const { previous } = manifest;
if (previous && (previous.playwright !== playwrightVersion || previous.threshold !== threshold || previous.arch !== arch)) {
  console.log(
    `\nWarning: ${previous.version} was taken with other tooling ` +
      `(Playwright ${previous.playwright}, threshold ${previous.threshold}, ${previous.arch ?? 'x64'}; ` +
      `now ${playwrightVersion}, ${threshold}, ${arch}). Changes may come from the tooling rather than the site.`,
  );
}

/**
 * The share of a changed shot's pixels that differ. Playwright's message
 * reads "123 pixels (ratio 0.01 of all image pixels) are different.", but
 * the ratio is rounded to two decimals, so the count is divided by the
 * image size instead.
 *
 * @param {import('./snap').ShotRecord} shot - a compared shot with an error
 * @returns {number|null} the percentage with two decimals (at least 0.01), or null if the message has no pixel count
 */
function diffPercent(shot) {
  const match = stripAnsi(shot.error).match(/(\d+) pixels \(ratio [\d.]+ of all image pixels\)/);
  if (!match) {
    return null;
  }
  const { width, height } = pngSize(path.join(dir, 'screenshots', shot.file));
  const percent = (Number(match[1]) / (width * height)) * 100;
  return Math.max(Math.round(percent * 100) / 100, 0.01);
}

/**
 * Reads a PNG's size from its header, without decoding the image.
 *
 * @param {string} file - the PNG's path
 * @returns {{width: number, height: number}} the size in pixels
 */
function pngSize(file) {
  const header = Buffer.alloc(24);
  const fd = fs.openSync(file, 'r');
  fs.readSync(fd, header, 0, 24, 0);
  fs.closeSync(fd);
  return { width: header.readUInt32BE(16), height: header.readUInt32BE(20) };
}

/**
 * Splits a screenshot file name into its parts.
 *
 * @param {string} file - "<name>--<viewport>.png" or "<user>--<name>--<viewport>.png"
 * @returns {{user: string, name: string, viewport: string}} the parts; anonymous without a user
 */
function parseFile(file) {
  const parts = file.replace(/\.png$/, '').split('--');
  return parts.length === 3
    ? { user: parts[0], name: parts[1], viewport: parts[2] }
    : { user: ANONYMOUS, name: parts[0], viewport: parts[1] };
}
