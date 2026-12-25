# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.2.0] - 2026-12-26

### Changed

- The app now declares Nextcloud 33 to 35 instead of 28 to 35. The file action is registered with `@nextcloud/files` 4, which the Files app of Nextcloud 28 to 32 does not read, so "Safe HTML preview" never appeared there.
- The app now declares PHP 8.2 or later (in `appinfo/info.xml` as well as `composer.json` and the README, which said 8.0). Nextcloud 33 and 34 do not run on older PHP and Nextcloud 35 needs 8.3, so no server that can run this app is cut off.
- The notice above the preview now also says that the previewed page can communicate with other servers. The sandbox has never blocked that; only the text is new.

### Fixed

- On a public share link, clicking an HTML file opens it again instead of sending the visitor to the login page. "Safe HTML preview" needs a logged-in user, so it is no longer offered on public share pages, where it had become the default click.
- "Safe HTML preview" is no longer offered for folders whose name ends in `.html` or `.htm`; it opened an empty 403 page.
- A file shared with "allow download" turned off is no longer served by the preview or raw route; both answer 403, as core's WebDAV does. Servers that allow viewing without download keep showing the preview. When a file is reachable through several mounts, the first one that may hand out the content is used instead of always the first one.
- The phone number rule no longer slows down on long runs of spaces, dashes or parentheses; it used to take time quadratic in the length of such a run.
- Phone numbers listed one per line, in columns, or one after another on a line (`03-1234-5678 090-1234-5678`, `ID 12345 090-1234-5678`) are redacted; a run carrying more than 15 digits used to be left alone as a whole. Numbers split across a line break or with two or more blanks inside them are not recognised.
- The `label` attribute is redacted. The browser shows it as the text of an `<option>` or `<optgroup>` in a select box, so an address or phone number written there was visible.
- A redaction rule that hits a regex engine limit no longer lets its text through unredacted; the whole text is shown as `[REDACTED-UNSCANNABLE]`.
- The credential rule also catches key names that end in a keyword (`access_token=`, `DB_PASSWORD=`), blanks around `=` or `:`, quoted values and JSON members (`"password": "…"`), `Bearer` tokens shorter than the long-token rule, and the password in a URL (`https://user:…@host/`). Only the value is replaced; the key and separator are kept as written, so `auth: abc` now reads `auth: [REDACTED]` rather than `auth=[REDACTED]`. English prose such as `secret = something` is redacted more often than before.
- Documents that the parser used to stop on part-way are shown in full: an HTML5 document that leaves out `<html>`, a fragment with a top-level void element such as `<hr>` or `<img>`, and nesting deeper than 256 levels. Such a document is parsed again with `<html>`/`<body>` added around it; others keep their shape. Past 4096 levels the text fallback is used, and so it is for a document nested deeper than 256 levels whose start tags times its end tags and `<body>` start tags exceed 400 million: parsing that one in full can take time quadratic in its size.
- Blanks and line breaks between elements are kept in a document without `<body>`: `<b>a</b> <b>b</b>` used to be shown as `ab`, and links listed one per line ran together. Such a document now also gets `<html>`/`<body>` added around it. Documents with a `<frameset>`, and those the parser reads differently once `<body>` is added (a `<noframes>`, a late `<body>` with attributes, text on both sides of a stray `</p>`), are shown as before.
- UTF-16 files with a byte order mark are read instead of showing two stray characters and a `<`.
- A document with a NUL byte in it is shown in full. Everything after the first NUL byte used to be missing from the preview without any message.
- The 5 MB limit also holds for the content that was read, not only for the size Nextcloud has on record, which can be out of date on external storage. The error message now names the limit.
- The preview tab has a title ("Safe HTML preview", translated) instead of showing its address, and the page states its language and names the frame for screen readers.
- Shift_JIS, EUC-JP, ISO-2022-JP and Windows-1252 / ISO-8859-1 documents declared in a `<meta>` tag are converted to UTF-8 as a whole, so `<script>` and `<style>` bodies no longer come back in the original encoding next to UTF-8 markup. The `<meta>` declaration in the preview now says `utf-8`. A document declared as one of these but already valid UTF-8 is kept as UTF-8.
- A `<script` or `<style` written inside `<xmp>`, `<iframe>`, `<noembed>`, `<noframes>` or `<noscript>`, or inside inline `<svg>` / `<math>`, no longer exempts the markup after it from redaction. Script and style bodies inside these elements and after `<plaintext>` are left to the parser again, so closing tags written inside them can be lost as before v0.1.4.
- What the browser shows as text inside `<textarea>`, `<title>`, `<xmp>`, `<iframe>`, `<noembed>`, `<noframes>` and `<noscript>`, and after `<plaintext>`, is redacted: a `<script>` or `<style>` body, a comment, a processing instruction or any attribute value written in there used to pass as markup. So is the body of a `<style>` inside `<select>` (but not inside a `<template>` there), and of a `<script>` or `<style>` after a `<frameset>` that replaces the body, where the browser ignores those tags. A `<frameset>` the browser ignores, after text or a tag that starts the body, or inside a text element, `<template>` or `<svg>`, leaves the scripts after it as written. Character references are decoded before the rules run; when only the decoded form matches, that text is served escaped.
- Markup written inside a `<script>` or `<style>` within inline `<svg>` / `<math>` is redacted. The browser shows HTML elements written there (`<p>…</p>`) outside the `<svg>`, but they used to pass as script or style text. Such a body is served as escaped text, with character references in it (`alice&#64;example.com`) decoded and redacted first, as the browser decodes them: the tags written in it are no longer drawn as elements, because the elements they opened could stay open after the `<svg>` / `<math>` and pull what follows into it. This also applies to a stashed body that the parser places inside `<svg>` / `<math>`. A body there that opens no tag outside its CDATA sections is left as written, and so is a `<script>` or `<style>` inside `<foreignObject>`, `<desc>`, `<title>`, `<mi>`, `<mo>`, `<mn>`, `<ms>`, `<mtext>` or an HTML `<annotation-xml>`, where it is HTML again. These count only in the namespace the browser gives them: `<svg>` written straight inside `<math>` is a MathML element, so its `<desc>` is not one, while an `<svg>` below an HTML tag that ends foreign content (`<math><b><svg>`) is a new root whose `<mi>` is not one either. Once such a tag has appeared inside `<svg>` / `<math>`, or a foreign script or style body holding markup, or an HTML `<title>`, `<textarea>`, `<xmp>`, `<iframe>`, `<noembed>`, `<noframes>`, `<noscript>` or `<plaintext>` inside an integration point, the end tags after it can close other elements in the browser, so every later `<script>` or `<style>` inside `<svg>` / `<math>` is treated as foreign.
- Base64 `data:` URIs wrapped over several lines in an attribute (as `base64` and `openssl base64` print them) are no longer redacted line by line, which broke the embedded image. A following line counts as payload only if it is base64 through to its end; in text, a line break still ends the payload.

## [0.1.6] - 2026-11-23

### Changed

- Declare support for Nextcloud 34 and 35. Install, enable, login-session preview and raw responses (CSP sandbox, redaction, per-user access) were verified on 33.0.10, 34.0.5 and 35.0.2 with the manually dispatched smoke workflow.
- Controller access rules use PHP attributes instead of docblock annotations.

### Added

- Safe HTML preview opens a page that says scripts in this preview are running. The file stays in a sandboxed frame without allow-same-origin.

## [0.1.5] - 2026-09-04

### Fixed

- Long file names, slugs and constants were replaced with `[REDACTED-SECRET]`. The
  long-token heuristic matched on length alone, and `_` and `-` are inside its
  character class, so any kebab or snake_case identifier of 24 characters or more read
  as one opaque token — `docs/reference_infrastructure.md` arrived as
  `docs/[REDACTED-SECRET].md`, and a document long enough to name itself lost its own
  file name. Candidates that split into short written words on `-` or `_` now pass
  through; anything without separators, with a part longer than 15 characters, with
  parts that alternate case, or containing `+` or `=` stays redacted. Present since
  0.1.0.
- Nine-digit employee numbers and year-month pairs such as `2026-08` were replaced
  with `[REDACTED-PHONE]`. The phone heuristic matched on character-run length, and
  spaces are inside its character class, so a padded ` 2026-08` or an 8-9 digit
  identifier counted as a phone number. Candidates are now kept only when they carry
  10-15 digits after ISO dates are stripped. Present since 0.1.0.

## [0.1.4] - 2026-07-27

### Fixed

- Closing tags written inside a `<script>` or `<style>` body were deleted from the
  preview. libxml's HTML parser ends a raw-text body at any `</`, not only at the
  element's own end tag, and drops the rest of it, so
  `var t = "<button><i></i>X</button>"` arrived as `var t = "<button><i>X"`. Every DOM
  the script then built came out mis-nested and the layout collapsed; CSS lost
  `content: "</td>"` the same way. Raw-text bodies are now held out of the document
  while it is parsed and put back verbatim afterwards. Present since 0.1.0, hidden
  behind the non-ASCII corruption that 0.1.3 fixed.
- A `<script>` body that spelled out the internal `<?xml encoding="utf-8" ?>` parsing
  prefix lost that string, because the prefix was stripped from the serialized document
  only after the body had been reinserted.

### Added

- `NOTICES.md` lists the third-party licenses that travel inside the `js/main.js` bundle.
  The list is taken from a webpack stats run, so it is what the bundle actually holds
  after tree shaking (17 packages) rather than the whole dependency closure (59).
  Regenerate with `npm run notices`; `npm run notices:check` fails when it is stale.

### Changed

- `LICENSE` now holds the full text of the GNU Affero General Public License, version 3.
  It previously contained only the "how to apply" notice and a link to the text, so no
  copy of the license travelled with the release tarball even though that notice says one
  did — and GitHub could not identify the license either. The copyright line and the
  definition of this app's "source code" moved to the License section of the README.

## [0.1.3] - 2026-07-27

### Fixed

- Non-ASCII content (Japanese, other non-Latin scripts, emoji) was served as decimal
  numeric character references. `DOMDocument::saveHTML()` escapes every code point
  >= 0x80, and browsers do not decode those inside `<script>` / `<style>` bodies, so
  previews of pages that build labels in JavaScript or set CSS `content` rendered raw
  `&#21517;` text and broken layout. Non-ASCII runs are now placeholder-swapped around
  serialization, so the served preview keeps the original UTF-8.
- ISO dates in prose were redacted as phone numbers. The phone pattern allows spaces
  and parentheses, so a match carried its surrounding padding and the ISO-date guard
  never fired: `検証資料 2026-07-17` became `検証資料[REDACTED-PHONE]`. Padding is now
  split off before the date check and re-emitted, which also preserves the spacing
  around genuinely redacted phone numbers.
- A leading UTF-8 BOM made the preview come back empty. The BOM ended up between the
  internal encoding declaration and the document, so parsing stopped right after it —
  which hit every file written by an editor that emits a BOM by default (Notepad,
  Excel's web export, PowerShell's `ConvertTo-Html`).
- Base64 `data:` URI payloads were redacted as opaque secrets, blanking out inline
  images. Such a payload is encoded binary, so the heuristics cannot recognise a secret
  in it but do match it by accident; base64 data URIs are now passed through. Data URIs
  that are not base64 stay in scope, since those carry readable text.
- Redaction walked only the first top-level node, so content following a `<script>` or
  `<style>` sibling was served unredacted.
- The `<?xml encoding="utf-8" ?>` prefix used to force UTF-8 parsing leaked into previews.
- Credential patterns (`password=`, `token=`, ...) were only matched inside query
  strings, and the replacement dropped the parameter name. The value is now matched
  as bounded ASCII, so prose in scripts without ASCII word breaks (Japanese, Chinese)
  is not swallowed up to the end of the text node.
- Long-token heuristic no longer swallows a host plus path as a single secret.
- Private/localhost URL matching required a real host boundary, so public hosts such as
  `internal.example.com` are no longer treated as private.
- Bare IPv4 redaction no longer overrides the `[REDACTED-PRIVATE-URL]` label.

### Changed

- The preview endpoint now serves HTML only (`.html` / `.htm` / `text/html` /
  `application/xhtml+xml`) and returns 415 otherwise, rejects files over 5 MiB with 413,
  and maps file-access failures to 404/500 instead of surfacing an exception.
- Content-Security-Policy is extended with `frame-ancestors 'self'; base-uri 'none'`
  alongside the existing `sandbox allow-scripts allow-popups` (still no `allow-same-origin`).
- File action id handling accepts large numeric ids as strings instead of `parseInt`,
  and preview tabs are opened with `noopener,noreferrer`.

## [0.1.2] - 2026-07-03

### Fixed

- App Store description rendered raw HTML tags as text: the App Store treats
  `info.xml` description as Markdown, so the description is now written in
  Markdown instead of HTML.

## [0.1.1] - 2026-07-03

### Changed

- Expanded the App Store description (features list, sandbox behaviour, limitations).
- Unified author/copyright attribution to "Hiroshi Ishizaka (ishizakahiroshi)" across `info.xml`, `composer.json`, `package.json` and `LICENSE`.

## [0.1.0] - 2026-06-19

### Added

- Initial public release of `safe_html_viewer`.
- File action registration for `.html` / `text/html` files.
- `/apps/safe_html_viewer/raw/{fileId}` endpoint returning HTML under strict CSP sandbox (`sandbox allow-scripts allow-popups`, no `allow-same-origin`).
- ACL enforcement via user folder view (only accessible files are returned).
- `RedactionService` with best-effort display-time redaction for:
  - Email addresses
  - Phone-like strings
  - IPv4 addresses
  - Private/localhost URLs
  - Credential query patterns (`password=`, `token=`, `api_key=`, ...)
  - Long opaque token-like strings
- Redaction only affects the served preview; original file content is untouched.
- Basic PHPUnit coverage for redaction rules.
- Documentation: README, SECURITY, CHANGELOG, AGENTS/CLAUDE guidance files.

### Security

- Sandbox is intentionally restrictive.
- Redaction is documented as best-effort (see README and SECURITY.md).

[0.2.0]: https://github.com/ishizakahiroshi/nextcloud-safe-html-viewer/releases/tag/v0.2.0
[0.1.6]: https://github.com/ishizakahiroshi/nextcloud-safe-html-viewer/releases/tag/v0.1.6
[0.1.5]: https://github.com/ishizakahiroshi/nextcloud-safe-html-viewer/releases/tag/v0.1.5
[0.1.4]: https://github.com/ishizakahiroshi/nextcloud-safe-html-viewer/releases/tag/v0.1.4
[0.1.3]: https://github.com/ishizakahiroshi/nextcloud-safe-html-viewer/releases/tag/v0.1.3
[0.1.2]: https://github.com/ishizakahiroshi/nextcloud-safe-html-viewer/releases/tag/v0.1.2
[0.1.1]: https://github.com/ishizakahiroshi/nextcloud-safe-html-viewer/releases/tag/v0.1.1
[0.1.0]: https://github.com/ishizakahiroshi/nextcloud-safe-html-viewer/releases/tag/v0.1.0
