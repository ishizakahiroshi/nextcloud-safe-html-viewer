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

await import('../js/src/main.js');
const files = await import('@nextcloud/files');

const action = files.getFileActions().find((a) => a.id === 'safe-html-viewer');
const root = '/files/alice';
const file = (name, mime) => new files.File({ source: `https://cloud.example.com/remote.php/dav${root}/${name}`, owner: 'alice', mime, root });
const folder = (name) => new files.Folder({ source: `https://cloud.example.com/remote.php/dav${root}/${name}`, owner: 'alice', root });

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
