// Checks what the release tarball contains.
//
// release.yml packs the tag commit with `git archive`, so .gitattributes
// (export-ignore) decides what reaches every Nextcloud server. This runs the
// same `git archive` on HEAD with the working tree's .gitattributes and checks
// that only the runtime tree, the bundle's source and the notices ship, and
// that the files the app needs are there.
// Run with: node --test scripts/release-tarball.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath(new URL('..', import.meta.url));

// Lists the regular files in a tar stream (ustar, with pax path overrides as
// git writes them for long names).
function tarEntries(buf) {
  const names = [];
  let paxPath = null;
  for (let at = 0; at + 512 <= buf.length; ) {
    const header = buf.subarray(at, at + 512);
    if (header.every((b) => b === 0)) break;
    const field = (start, len) => header.subarray(start, start + len).toString('utf8').replace(/\0.*$/s, '');
    const size = parseInt(field(124, 12).trim() || '0', 8);
    const type = String.fromCharCode(header[156] || 0x30);
    const prefix = field(345, 155);
    const name = prefix ? `${prefix}/${field(0, 100)}` : field(0, 100);
    const body = buf.subarray(at + 512, at + 512 + size);
    if (type === 'x') {
      const m = body.toString('utf8').match(/^\d+ path=(.*)$/m);
      paxPath = m ? m[1] : null;
    } else if (type !== 'g') {
      if (type === '0' || type === '\0') names.push(paxPath ?? name);
      paxPath = null;
    }
    at += 512 + Math.ceil(size / 512) * 512;
  }
  return names;
}

const tar = execFileSync('git', ['archive', '--format=tar', '--worktree-attributes', 'HEAD'], {
  cwd: ROOT,
  maxBuffer: 256 * 1024 * 1024,
});
const shipped = tarEntries(tar).sort();

// What may ship: the runtime tree, the source of the tracked bundle (AGPL), and
// the licence, notices and user-facing docs.
const ALLOWED = [
  /^appinfo\//,
  /^lib\//,
  /^l10n\//,
  /^js\/main\.js$/,
  /^js\/main\.js\.LICENSE\.txt$/,
  /^js\/src\//,
  /^(LICENSE|NOTICES\.md|README\.md|CHANGELOG\.md|SECURITY\.md)$/,
];

test('the archive lists files', () => {
  assert.ok(shipped.length > 0, 'git archive produced no files');
});

test('only the runtime tree, the bundle source and the notices ship', () => {
  const extra = shipped.filter((name) => !ALLOWED.some((re) => re.test(name)));
  assert.deepEqual(extra, [], 'files in the release tarball that the app does not need');
});

test('the files the app needs ship', () => {
  for (const name of ['appinfo/info.xml', 'appinfo/routes.php', 'lib/AppInfo/Application.php', 'js/main.js', 'LICENSE', 'NOTICES.md']) {
    assert.ok(shipped.includes(name), `${name} is missing from the release tarball`);
  }
});
