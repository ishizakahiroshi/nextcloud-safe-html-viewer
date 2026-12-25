// Structural checks for .github/workflows/release.yml.
//
// The release workflow holds the App Store token and the app signing key, so
// these tests pin down the shape that keeps them away from code that does not
// need them: a secret-free build job, a publish job whose only action is the
// pinned first-party download-artifact, Node confined to a job that holds and
// produces nothing, every action pinned to a commit, and a signature made over
// the tarball the build job produced (not over a copy fetched back from a URL).
// Run with: node --test scripts/release-workflow.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const workflowPath = new URL('../.github/workflows/release.yml', import.meta.url);
const text = readFileSync(workflowPath, 'utf8');

// Every line of the file, numbered, with full-line comments and blank lines
// dropped. The checks below work on these numbered lines so that a line the
// small reader puts in an unexpected place is still seen by the whole-file
// checks (fail closed rather than silently skipped).
const lines = text
  .split(/\r?\n/)
  .map((raw, n) => ({ n, raw }))
  .filter(({ raw }) => !/^\s*(#.*)?$/.test(raw));

const indentOf = (line) => line.raw.match(/^ */)[0].length;

// A secret can be read through any expression that names the secrets context
// (secrets.X, secrets['X'], toJSON(secrets), ...) or handed on wholesale with a
// `secrets:` key (for example `secrets: inherit` on a reusable workflow call).
const SECRET_EXPR = /\$\{\{[^}]*\bsecrets\b/;
const SECRET_KEY = /^\s*(- )?secrets\s*:/;
const lineReferencesSecrets = (line) => SECRET_EXPR.test(line.raw) || SECRET_KEY.test(line.raw);
const referencesSecrets = (list) => list.some(lineReferencesSecrets);

// A deliberately small reader for the block layout this workflow uses: jobs at
// indent 2, job keys at indent 4, step items ("- ") at indent 6 and step keys at
// indent 8. The layout test below fails if the file stops following it.
function parseWorkflow(source) {
  const top = [];
  const jobs = new Map();
  let inJobs = false;
  let job = null;
  let step = null;
  for (const line of source) {
    const indent = indentOf(line);
    if (indent === 0) {
      inJobs = /^jobs:\s*$/.test(line.raw);
      job = null;
      step = null;
      if (!inJobs) top.push(line);
      continue;
    }
    if (!inJobs) {
      top.push(line);
      continue;
    }
    if (indent === 2) {
      job = { name: line.raw.trim().replace(/:.*$/, ''), head: line, own: [], steps: [] };
      jobs.set(job.name, job);
      step = null;
      continue;
    }
    if (!job) continue;
    if (indent === 6 && line.raw.trimStart().startsWith('- ')) {
      step = [line];
      job.steps.push(step);
      continue;
    }
    if (step && indent >= 8) {
      step.push(line);
      continue;
    }
    step = null;
    job.own.push(line);
  }
  return { top, jobs };
}

// Lines that belong to the named indent-8 key of a step (the key line itself
// for the "- key:" form is included as well).
function stepSection(step, key) {
  const out = [];
  const head = step[0].raw.trimStart().replace(/^- /, '');
  let inside = head.startsWith(`${key}:`);
  if (inside) out.push(step[0]);
  for (const line of step.slice(1)) {
    if (indentOf(line) === 8) {
      inside = line.raw.trimStart().startsWith(`${key}:`);
      if (inside) out.push(line);
      continue;
    }
    if (inside) out.push(line);
  }
  return out;
}

const USES = /^\s*(- )?uses\s*:/;
const usesOf = (step) => {
  const line = step.find((l) => USES.test(l.raw));
  return line ? line.raw.replace(USES, '').replace(/\s+#.*$/, '').trim() : null;
};
const join = (list) => list.map((l) => l.raw).join('\n');
const stepText = (step) => join(step);
const jobLines = (job) => [...job.own, ...job.steps.flat()];
const jobText = (job) => join(jobLines(job));
const inReleaseEnvironment = (job) => job.own.some((l) => /^\s{4}environment:\s*release\s*$/.test(l.raw));
const NODE_TOOLING = /\b(npm|npx|node|yarn|pnpm)\b|setup-node/;

const { top, jobs } = parseWorkflow(lines);
const allSteps = [...jobs.values()].flatMap((job) => job.steps.map((step) => ({ job, step })));

test('the workflow has jobs to check', () => {
  assert.ok(jobs.size > 0, 'no jobs found in release.yml');
});

test('release.yml keeps the block layout these checks read', () => {
  for (const job of jobs.values()) {
    assert.match(job.head.raw, /^ {2}[A-Za-z0-9_-]+:\s*$/, `job line ${job.head.n + 1} is not a plain block mapping`);
  }
  const flow = lines.filter(({ raw }) => /^\s*- \{/.test(raw));
  assert.deepEqual(flow.map((l) => l.n + 1), [], 'flow-style steps are not understood by these checks');
  const rawUses = lines.filter((l) => /\buses\s*:/.test(l.raw)).length;
  const parsedUses = allSteps.filter(({ step }) => usesOf(step) !== null).length;
  assert.equal(parsedUses, rawUses, 'some uses: lines are not where the checks expect steps to be');
});

test('every action is pinned to a full commit SHA', () => {
  const loose = allSteps
    .map(({ job, step }) => ({ job: job.name, uses: usesOf(step) }))
    .filter(({ uses }) => uses !== null && !/@[0-9a-f]{40}$/.test(uses));
  assert.deepEqual(loose, [], 'actions referenced by a tag or branch instead of a commit');
});

test('no secret is exposed at workflow or job level', () => {
  assert.ok(!referencesSecrets(top), 'a secret is referenced at workflow level');
  for (const job of jobs.values()) {
    assert.ok(!referencesSecrets(job.own), `job "${job.name}" references a secret outside its steps`);
  }
});

test('secrets reach only the env of the step that uses them, inside the release environment', () => {
  // Line numbers that are allowed to name a secret: the env block of a step in
  // a job that runs in the release environment.
  const allowed = new Set();
  for (const { job, step } of allSteps) {
    if (!inReleaseEnvironment(job)) continue;
    for (const line of stepSection(step, 'env')) allowed.add(line.n);
  }
  // Every line in the whole file that names a secret, however the reader
  // grouped it, has to be one of those.
  const outside = lines.filter((l) => lineReferencesSecrets(l) && !allowed.has(l.n));
  assert.deepEqual(
    outside.map((l) => `${l.n + 1}: ${l.raw.trim()}`),
    [],
    'a secret is referenced outside a step env of the release-environment job',
  );
});

test('the job that holds the signing secrets runs no Node tooling and no action except download-artifact', () => {
  // actions/download-artifact (first party, pinned) is the one accepted action
  // here: it runs before the secret step, and the secret step's env is the only
  // place the secrets appear.
  const holders = [...jobs.values()].filter((job) => referencesSecrets(jobLines(job)));
  assert.ok(holders.length > 0, 'no job publishes to the App Store');
  for (const job of holders) {
    for (const step of job.steps) {
      const uses = usesOf(step);
      if (uses !== null) {
        assert.match(uses, /^actions\/download-artifact@/, `job "${job.name}" runs action ${uses}`);
      }
      assert.doesNotMatch(stepText(step), NODE_TOOLING, `job "${job.name}" runs Node tooling`);
    }
  }
});

test('a tag that does not match the version in info.xml stops the build job', () => {
  const step = text.split(/\r?\n(?=      - )/).find((s) => s.includes('- name: Check the tag matches the app version'));
  assert.ok(step, 'release.yml has no step comparing the tag with appinfo/info.xml');
  assert.ok(text.indexOf(step) < text.indexOf('id: pack'), 'the check has to run before the tarball is packed');
  assert.match(step, /GITHUB_REF_NAME/);
  assert.match(step, /appinfo\/info\.xml/);
  assert.match(step, /exit 1/);
});

test('Node runs only in a job that holds, writes and hands on nothing', () => {
  const nodeJobs = [...jobs.values()].filter((job) => NODE_TOOLING.test(jobText(job)));
  for (const job of nodeJobs) {
    assert.ok(!referencesSecrets(jobLines(job)), `job "${job.name}" runs Node and references a secret`);
    assert.ok(!inReleaseEnvironment(job), `job "${job.name}" runs Node in the release environment`);
    assert.doesNotMatch(join(job.own), /\b(environment|outputs)\s*:|contents:\s*write/, `job "${job.name}" runs Node with an environment, outputs or write access`);
    for (const step of job.steps) {
      assert.doesNotMatch(usesOf(step) ?? '', /upload-artifact|cache@/, `job "${job.name}" runs Node and uploads or caches files`);
    }
  }
  const packers = [...jobs.values()].filter((job) => job.steps.some((step) => /upload-artifact@/.test(usesOf(step) ?? '')));
  assert.ok(packers.length > 0, 'no job uploads the release tarball');
  for (const job of packers) {
    assert.ok(!nodeJobs.includes(job), `job "${job.name}" builds with Node and packs the tarball`);
  }
});

test('publish waits for a fresh rebuild that matches the committed bundle', () => {
  const checker = [...jobs.values()].find((job) => /cmp \S+\/main\.js"? js\/main\.js\s*$/m.test(jobText(job)));
  assert.ok(checker, 'no job compares js/main.js with a fresh build');
  const publishers = [...jobs.values()].filter(inReleaseEnvironment);
  assert.ok(publishers.length > 0, 'no job runs in the release environment');
  for (const job of publishers) {
    const needs = join(job.own.filter((l) => /^\s{4}needs\s*:/.test(l.raw)));
    assert.match(needs, new RegExp(`\\b${checker.name}\\b`), `job "${job.name}" does not wait for "${checker.name}"`);
  }
});

test('only the release-environment job can write to the repository', () => {
  assert.doesNotMatch(join(top), /contents:\s*write/, 'contents: write is granted to every job');
  for (const job of jobs.values()) {
    if (!/contents:\s*write/.test(join(job.own))) continue;
    assert.ok(inReleaseEnvironment(job), `job "${job.name}" can write without the release environment`);
  }
});

test('checkout uses the full tag ref and does not persist the token', () => {
  const checkouts = allSteps.filter(({ step }) => /^actions\/checkout@/.test(usesOf(step) ?? ''));
  assert.ok(checkouts.length > 0, 'release.yml no longer checks out the repository');
  for (const { job, step } of checkouts) {
    const withBlock = join(stepSection(step, 'with'));
    assert.match(withBlock, /persist-credentials:\s*false/, `checkout in "${job.name}" persists credentials`);
    assert.match(withBlock, /ref:\s*\$\{\{\s*github\.ref\s*\}\}/, `checkout in "${job.name}" does not pin the tag ref`);
  }
});

test('a re-run reuses an existing release only when its asset is the verified tarball', () => {
  const creator = allSteps.find(({ step }) => /gh release create/.test(stepText(step)));
  assert.ok(creator, 'no step creates the GitHub Release');
  const body = stepText(creator.step);
  assert.match(body, /releases\/tags\//, 'the step does not look for an existing release before creating one');
  assert.match(body, /"sha256:\$EXPECTED_SHA256"/, 'an existing asset is not compared with the verified digest');
  assert.match(body, /EXPECTED_SHA256:\s*\$\{\{\s*needs\.build\.outputs\.sha256\s*\}\}/, 'the step does not get the build digest');
  assert.doesNotMatch(body, /--clobber/, 'an existing asset may be overwritten');
});

test('the signature is made over the verified local tarball, not a downloaded copy', () => {
  assert.doesNotMatch(text, /\bwget\b|gh release download|R0Wi\//, 'the tarball is fetched back before signing');
  const signer = [...jobs.values()].find((job) => /openssl dgst -sha512 -sign/.test(jobText(job)));
  assert.ok(signer, 'no step signs the tarball');
  const signAt = signer.steps.findIndex((step) => /openssl dgst -sha512 -sign/.test(stepText(step)));
  const verifyAt = signer.steps.findIndex((step) => /sha256sum (-c|--check)/.test(stepText(step)));
  assert.ok(verifyAt !== -1 && verifyAt < signAt, 'the tarball digest is not checked before it is signed');
  const signStep = stepText(signer.steps[signAt]);
  assert.match(signStep, /umask 077/, 'the key file is written without a restrictive umask');
  assert.match(signStep, /RUNNER_TEMP/, 'the key file is not kept in the runner temp directory');
  assert.match(signStep, /trap .*rm -f/, 'the key file is not removed on exit');
});
