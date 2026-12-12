// Turns Playwright's JSON report into manifest.json and diffs/.
// Exits non-zero on anything that isn't a visual change (navigation errors,
// missing selectors, failed logins), so a broken spec never looks like one.

import fs from 'node:fs';
import path from 'node:path';

const dir = import.meta.dirname;
const ANONYMOUS = 'anonymous';

const readJson = (file) => JSON.parse(fs.readFileSync(path.join(dir, file), 'utf8'));
const stripAnsi = (text = '') => text.replace(/\u001b\[[0-9;]*m/g, '');
const firstLine = (text) => stripAnsi(text).trim().split('\n')[0];
// The reporter appends a code frame and stack to the message snap() recorded.
const sameError = (recorded, reported) => stripAnsi(reported).startsWith(stripAnsi(recorded).trim());
const listPngs = (sub) =>
  fs.existsSync(path.join(dir, sub)) ? fs.readdirSync(path.join(dir, sub)).filter((f) => f.endsWith('.png')) : [];

if (!fs.existsSync(path.join(dir, 'report.json'))) {
  console.error('results: report.json is missing, Playwright did not run');
  process.exit(1);
}
const report = readJson('report.json');
const failures = (report.errors ?? []).map((error) => error.message);

const shots = [];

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

const entries = shots.map((shot) => {
  const entry = { name: shot.name, user: shot.user, viewport: shot.viewport, file: shot.file };
  if (shot.status === 'added') {
    return { ...entry, status: 'added' };
  }
  if (!shot.error) {
    return { ...entry, status: 'unchanged' };
  }
  const changed = { ...entry, status: 'changed', diffPercent: diffPercent(shot) };
  if (shot.diff && fs.existsSync(shot.diff)) {
    changed.diff = `diffs/${shot.file}`;
    fs.copyFileSync(shot.diff, path.join(dir, changed.diff));
  }
  return changed;
});

// Baseline images nobody took this time: the page was dropped from the specs.
for (const file of listPngs('baseline')) {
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

const count = (status) => entries.filter((e) => e.status === status).length;
const baselineManifest = fs.existsSync(path.join(dir, 'baseline-manifest.json')) ? readJson('baseline-manifest.json') : null;

const manifest = {
  schema: 1,
  project: process.env.VR_PROJECT ?? '',
  head: {
    ref: process.env.VR_REF ?? '',
    sha: process.env.VR_SHA ?? '',
    capturedAt: new Date().toISOString().replace(/\.\d{3}Z$/, 'Z'),
  },
  baseline: baselineManifest ? baselineManifest.head : null,
  tooling: process.env.VR_TOOLING ?? 'dev',
  playwright: JSON.parse(fs.readFileSync(path.join(dir, 'node_modules/@playwright/test/package.json'), 'utf8')).version,
  threshold: readJson('package.json').visualRegression.threshold,
  ...(process.env.VR_SPECS_FROM ? { specsFrom: process.env.VR_SPECS_FROM } : {}),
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

const { summary } = manifest;
console.log(
  `\n${summary.total} screenshots: ${summary.changed} changed, ${summary.added} added, ` +
    `${summary.removed} removed, ${summary.unchanged} unchanged` +
    (manifest.baseline ? ` (compared with ${manifest.baseline.ref})` : ' (no baseline)'),
);
for (const e of entries.filter((e) => e.status !== 'unchanged')) {
  console.log(`  ${e.status.padEnd(8)} ${e.file}${e.diffPercent !== undefined ? ` (${e.diffPercent}%)` : ''}`);
}

function diffPercent(shot) {
  // Playwright: "123 pixels (ratio 0.01 of all image pixels) are different."
  // The ratio is rounded to two decimals, so use the count with the image size.
  const match = stripAnsi(shot.error).match(/(\d+) pixels \(ratio [\d.]+ of all image pixels\)/);
  if (!match) {
    return null;
  }
  const { width, height } = pngSize(path.join(dir, 'screenshots', shot.file));
  const percent = (Number(match[1]) / (width * height)) * 100;
  return Math.max(Math.round(percent * 100) / 100, 0.01);
}

function pngSize(file) {
  const header = Buffer.alloc(24);
  const fd = fs.openSync(file, 'r');
  fs.readSync(fd, header, 0, 24, 0);
  fs.closeSync(fd);
  return { width: header.readUInt32BE(16), height: header.readUInt32BE(20) };
}

function parseFile(file) {
  const parts = file.replace(/\.png$/, '').split('--');
  return parts.length === 3
    ? { user: parts[0], name: parts[1], viewport: parts[2] }
    : { user: ANONYMOUS, name: parts[0], viewport: parts[1] };
}
