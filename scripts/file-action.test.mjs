// Checks when the "Safe HTML preview" file action is offered (js/src/main.js).
//
// The preview route needs a logged-in user, so on a public share link the action
// must not be offered: it is the default click there, and it sent the visitor to
// the login page instead of opening the file. The route also serves files only,
// so a folder whose name ends in .html must not get the action either.
//
// js/src/main.js is loaded as it is, with the few browser globals the Nextcloud
// packages read at import time stubbed out. ci.yml compares js/main.js with a
// fresh build of this source.
// Run with: node --test scripts/file-action.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';

// Initial state the page would carry, keyed "<app>-<key>" as @nextcloud/initial-state reads it.
const initialState = {};
// Older public share pages mark themselves with a hidden input instead.
let legacyPublicInput = false;

globalThis.window = globalThis;
globalThis.document = {
  readyState: 'complete',
  addEventListener() {},
  removeEventListener() {},
  documentElement: { dataset: {}, lang: 'en', getAttribute: () => null },
  head: { dataset: {} },
  getElementById: () => null,
  getElementsByTagName: () => [],
  querySelector(selector) {
    const match = /^#initial-state-(.+)$/.exec(selector);
    if (match && initialState[match[1]] !== undefined) {
      return { value: Buffer.from(JSON.stringify(initialState[match[1]])).toString('base64') };
    }
    if (legacyPublicInput && selector === 'input#isPublic[type="hidden"][name="isPublic"][value="1"]') {
      return {};
    }
    return null;
  },
};
globalThis.OC = { webroot: '' };
globalThis._oc_webroot = '';
globalThis.open = () => null;

await import('../js/src/main.js');
const files = await import('@nextcloud/files');

const action = files.getFileActions().find((a) => a.id === 'safe-html-viewer');
const root = '/files/alice';
// The type and public-share cases need an otherwise previewable file.
const metadata = { permissions: files.Permission.READ, size: 128 };
const file = (name, mime, id = 42) => new files.File({ ...metadata, id, source: `https://cloud.example.com/remote.php/dav${root}/${name}`, owner: 'alice', mime, root });
const folder = (name) => new files.Folder({ ...metadata, id: 42, source: `https://cloud.example.com/remote.php/dav${root}/${name}`, owner: 'alice', root });

// @nextcloud/initial-state keeps what it has read for the life of the page, so the
// cache is dropped around each case.
function onPublicShare(isPublic, check) {
  initialState['files_sharing-isPublic'] = isPublic;
  delete window._nc_initial_state;
  try {
    check();
  } finally {
    delete initialState['files_sharing-isPublic'];
    delete window._nc_initial_state;
  }
}

test('the action is registered', () => {
  assert.ok(action, 'no file action with id safe-html-viewer');
});

test('it is offered for HTML files', () => {
  assert.equal(action.enabled({ nodes: [file('report.html', 'text/html')] }), true);
  assert.equal(action.enabled({ nodes: [file('page.htm', 'application/octet-stream')] }), true);
  assert.equal(action.enabled({ nodes: [file('page', 'application/xhtml+xml')] }), true);
});

test('it is not offered for other files', () => {
  assert.equal(action.enabled({ nodes: [file('notes.txt', 'text/plain')] }), false);
  assert.equal(action.enabled({ nodes: [file('a.html', 'text/html'), file('b.txt', 'text/plain')] }), false);
});

test('it is not offered for a folder whose name ends in .html', () => {
  assert.equal(action.enabled({ nodes: [folder('site.html')] }), false);
  assert.equal(action.enabled({ nodes: [folder('old.htm')] }), false);
});

test('it is not offered on a public share page', () => {
  onPublicShare(true, () => {
    assert.equal(action.enabled({ nodes: [file('report.html', 'text/html')] }), false);
  });
  onPublicShare(false, () => {
    assert.equal(action.enabled({ nodes: [file('report.html', 'text/html')] }), true);
  });
  legacyPublicInput = true;
  try {
    assert.equal(action.enabled({ nodes: [file('report.html', 'text/html')] }), false);
  } finally {
    legacyPublicInput = false;
  }
});

const html = { ...metadata, fileid: 42, type: files.FileType.File, basename: 'report.html' };
const limit = 5 * 1024 * 1024;

test('it opens the current file in a separate tab on each visit to the list', async (t) => {
  const open = t.mock.method(window, 'open');
  const ctx = { nodes: [{ ...html, size: limit }] };
  assert.equal(action.enabled(ctx), true);
  await action.exec(ctx);
  ctx.nodes = [file('report.html', 'text/html', '9007199254740993')];
  assert.equal(action.enabled(ctx), true);
  await action.exec(ctx);
  assert.deepEqual(open.mock.calls.map(call => call.arguments), [
    ['/index.php/apps/safe_html_viewer/preview/42', '_blank', 'noopener,noreferrer'],
    ['/index.php/apps/safe_html_viewer/preview/9007199254740993', '_blank', 'noopener,noreferrer'],
  ]);
});

test('it opens the one file in an array selection', async (t) => {
  const open = t.mock.method(window, 'open');
  assert.equal(action.enabled([html]), true);
  await action.exec([html]);
  assert.equal(open.mock.callCount(), 1);
});

for (const [reason, nodes] of [
  ['an empty selection', []],
  ['two HTML files', [html, { ...html, fileid: 43 }]],
  ['a folder', [folder('site.html')]],
  ['no permissions', [{ ...html, permissions: files.Permission.NONE }]],
  ['update without read', [{ ...html, permissions: files.Permission.UPDATE }]],
  ['unknown size', [{ ...html, size: -1 }]],
  ['a file over the limit', [{ ...html, size: limit + 1 }]],
  ['no file id', [{ ...html, fileid: undefined }]],
  ['a zero id', [{ ...html, fileid: '00' }]],
  ['an unsafe numeric id', [{ ...html, fileid: Number('9007199254740993') }]],
]) {
  test(`it rechecks the selection and skips preview for ${reason}`, async (t) => {
    const open = t.mock.method(window, 'open');
    const ctx = { nodes: [html] };
    assert.equal(action.enabled(ctx), true);
    ctx.nodes = nodes;
    await action.exec(ctx);
    assert.equal(open.mock.callCount(), 0);
    assert.equal(action.enabled(ctx), false);
  });
}
