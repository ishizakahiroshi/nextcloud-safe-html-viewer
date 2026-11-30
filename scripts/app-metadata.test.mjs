// Checks that the Nextcloud versions appinfo/info.xml declares are ones the
// shipped bundle can work on, and that the README and docs say the same.
//
// js/main.js registers the file action through @nextcloud/files 4, which puts
// it in the window._nc_files_scope.v4_0 registry. Only the Files app of
// Nextcloud 33 and later reads that registry; 28 to 32 read
// window._nc_fileactions (@nextcloud/files 3), so on those versions the
// "Safe HTML preview" action never appears.
// Run with: node --test scripts/app-metadata.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const read = (path) => readFileSync(new URL(`../${path}`, import.meta.url), 'utf8');

const infoXml = read('appinfo/info.xml');
const range = infoXml.match(/<nextcloud\s+min-version="(\d+)"\s+max-version="(\d+)"\s*\/>/);
const minVersion = range ? Number(range[1]) : NaN;
const maxVersion = range ? Number(range[2]) : NaN;

// First Nextcloud major whose Files app reads the @nextcloud/files 4 registry.
const FIRST_V4_REGISTRY = 33;

test('info.xml declares a min and max Nextcloud version', () => {
  assert.ok(range, 'no <nextcloud min-version=".." max-version=".."/> in appinfo/info.xml');
  assert.ok(minVersion <= maxVersion, `min-version ${minVersion} is above max-version ${maxVersion}`);
});

test('min-version is not below the first Nextcloud that reads the registry the bundle uses', () => {
  const bundle = read('js/main.js');
  const usesV4Registry = bundle.includes('_nc_files_scope');
  const usesV3Registry = bundle.includes('_nc_fileactions');
  assert.ok(usesV4Registry || usesV3Registry, 'js/main.js registers its file action in no known registry');
  if (usesV4Registry && !usesV3Registry) {
    assert.ok(
      minVersion >= FIRST_V4_REGISTRY,
      `info.xml allows Nextcloud ${minVersion}, but the bundle registers only with @nextcloud/files 4, which Nextcloud ${FIRST_V4_REGISTRY} and later read`,
    );
  }
});

test('the README states the same Nextcloud range as info.xml', () => {
  const readme = read('README.md');
  const stated = readme.match(/^- Nextcloud (\d+) – (\d+)\s*$/m);
  assert.ok(stated, 'README.md has no "- Nextcloud A – B" line under Requires');
  assert.deepEqual([Number(stated[1]), Number(stated[2])], [minVersion, maxVersion]);
});

test('docs/maintenance.md states the same Nextcloud range as info.xml', () => {
  const doc = read('docs/maintenance.md');
  const stated = doc.match(/declares Nextcloud (\d+) to (\d+)/);
  assert.ok(stated, 'docs/maintenance.md does not say which range the app declares');
  assert.deepEqual([Number(stated[1]), Number(stated[2])], [minVersion, maxVersion]);
});
