<?php

declare(strict_types=1);

namespace OCA\SafeHtmlViewer\Service;

/**
 * Best-effort redaction of potentially sensitive strings in HTML content.
 *
 * - Applied only on display (original file is never modified).
 * - Operates primarily on text nodes and selected attribute values.
 * - Uses heuristics; not a security guarantee. See SECURITY.md and README.
 */
class RedactionService {

	/**
	 * Redact the provided HTML string.
	 */
	public function redact(string $html): string {
		// libxml ends the document at a NUL byte and reports no error, so everything after one
		// was missing from the preview. The browser skips NUL bytes in text; they go before
		// anything reads the document. After the conversion, as UTF-16 is full of them.
		$html = str_replace("\0", '', $this->toUtf8($html));

		$trimmed = trim($html);
		if ($trimmed === '') {
			return $html;
		}

		// libxml's HTML parser ends a <script>/<style> body at any "</", not only at that
		// element's own end tag, and discards the rest of the body. A closing tag written
		// inside a JavaScript string ("<button><i></i>X</button>") therefore vanishes and
		// every DOM the script builds afterwards comes out mis-nested; CSS loses the same
		// way in content:"</td>". Those bodies are never redacted (see redactNode()), so
		// they do not need to reach the DOM at all: they are stashed behind ASCII
		// placeholders and put back verbatim after serialization.
		//
		// If a placeholder does not come back, the document is redone without stashing.
		// libxml can put one where the placeholder stops being the body of its element —
		// "<script src=\"a.js\"/>" is read as self-closing, which leaves the placeholder in
		// the surrounding text where the long-token rule then redacts it — and serving that
		// would delete the stashed body without a trace. The unstashed pass loses closing
		// tags inside the body the way v0.1.3 did, but nothing disappears.
		$unparsable = false;
		$out = $this->redactRoundtrip($html, true, $unparsable);
		if ($out === null && !$unparsable) {
			$out = $this->redactRoundtrip($html, false, $unparsable);
		}

		// Fall back to simple text redaction if the document cannot be parsed at all.
		return $out ?? $this->redactText($html);
	}

	/**
	 * Encodings a document may declare that are converted before parsing, keyed by the
	 * lower-cased label (WHATWG Encoding labels). Anything else is left to libxml as before.
	 */
	private const LEGACY_CHARSETS = [
		'shift_jis' => 'CP932', 'shift-jis' => 'CP932', 'sjis' => 'CP932', 'x-sjis' => 'CP932',
		'ms_kanji' => 'CP932', 'csshiftjis' => 'CP932', 'windows-31j' => 'CP932',
		'ms932' => 'CP932', 'cp932' => 'CP932',
		'euc-jp' => 'eucJP-win', 'x-euc-jp' => 'eucJP-win', 'cseucpkdfmtjapanese' => 'eucJP-win',
		'iso-2022-jp' => 'ISO-2022-JP-MS', 'csiso2022jp' => 'ISO-2022-JP-MS',
		'windows-1252' => 'Windows-1252', 'cp1252' => 'Windows-1252', 'x-cp1252' => 'Windows-1252',
		'iso-8859-1' => 'Windows-1252', 'iso8859-1' => 'Windows-1252', 'iso_8859-1' => 'Windows-1252',
		'latin1' => 'Windows-1252', 'l1' => 'Windows-1252', 'us-ascii' => 'Windows-1252',
		'ascii' => 'Windows-1252',
	];

	/** How far into the document a <meta> charset declaration is looked for. */
	private const CHARSET_PRESCAN_BYTES = 8192;

	/** A charset declaration inside one <meta> tag, as an attribute or in content="". */
	private const META_CHARSET = '/(\bcharset\s*=\s*["\']?\s*)([A-Za-z0-9._:-]+)/i';

	/**
	 * Bring the whole document to UTF-8 before anything else looks at it.
	 *
	 * Everything downstream assumes UTF-8: the encoding PI given to libxml, the stashed
	 * <script>/<style> bodies that go back verbatim, and the charset=utf-8 the response is
	 * served with. A UTF-16 file stopped libxml at its first NUL byte, and a Shift_JIS one
	 * came back with its markup converted by libxml but its stashed bodies in the original
	 * bytes. So the encoding is decided once here — byte order mark, then a <meta>
	 * declaration, then UTF-8 — and a converted document gets its declaration rewritten to
	 * utf-8 so that libxml does not decode it a second time.
	 */
	private function toUtf8(string $html): string {
		// A UTF-8 BOM would end up between the encoding PI and the document, which makes
		// libxml stop right after it and return an otherwise empty preview.
		if (str_starts_with($html, "\xEF\xBB\xBF")) {
			return substr($html, 3);
		}
		if (!function_exists('mb_convert_encoding')) {
			return $html;
		}

		if (str_starts_with($html, "\xFF\xFE")) {
			$from = 'UTF-16LE';
			$html = substr($html, 2);
		} elseif (str_starts_with($html, "\xFE\xFF")) {
			$from = 'UTF-16BE';
			$html = substr($html, 2);
		} else {
			$label = $this->declaredCharset($html);
			$from = $label === null ? null : (self::LEGACY_CHARSETS[$label] ?? null);
			if ($from === null) {
				return $html;
			}
			// Valid UTF-8 that carries non-ASCII bytes is not what a file in one of these
			// encodings looks like; the declaration is wrong and the bytes are kept.
			// (ISO-2022-JP is all ASCII, so it never takes this branch.)
			if (preg_match('/[\x80-\xFF]/', $html) === 1 && mb_check_encoding($html, 'UTF-8')) {
				$from = 'UTF-8';
			}
		}

		$converted = $from === 'UTF-8' ? $html : mb_convert_encoding($html, 'UTF-8', $from);
		if (!is_string($converted)) {
			return $html;
		}
		return $this->declareUtf8($converted);
	}

	/**
	 * Lower-cased charset label of the first <meta> declaring one near the start, or null.
	 */
	private function declaredCharset(string $html): ?string {
		foreach ($this->metaTags($html, self::CHARSET_PRESCAN_BYTES) as [$start, $length]) {
			if (preg_match(self::META_CHARSET, substr($html, $start, $length), $m) === 1) {
				return strtolower($m[2]);
			}
		}
		return null;
	}

	/**
	 * Rewrite every <meta> charset declaration to utf-8.
	 */
	private function declareUtf8(string $html): string {
		$out = '';
		$emitted = 0;
		foreach ($this->metaTags($html, strlen($html)) as [$start, $length]) {
			$tag = substr($html, $start, $length);
			$rewritten = preg_replace(self::META_CHARSET, '${1}utf-8', $tag);
			if (!is_string($rewritten) || $rewritten === $tag) {
				continue;
			}
			$out .= substr($html, $emitted, $start - $emitted) . $rewritten;
			$emitted = $start + $length;
		}
		return $out . substr($html, $emitted);
	}

	/**
	 * Offset and length of each <meta> start tag that begins before $limit.
	 *
	 * Walked like stashRawTextBodies() so that a "<meta" inside a comment, an attribute
	 * value or a raw-text body is not taken for one.
	 *
	 * @return list<array{int, int}>
	 */
	private function metaTags(string $html, int $limit): array {
		$tags = [];
		$scan = 0;
		while (($lt = strpos($html, '<', $scan)) !== false && $lt < $limit) {
			$token = $this->readTag($html, $lt);
			if ($token === null) {
				break;
			}
			[$name, $isEndTag, $scan] = $token;
			if ($name === null || $isEndTag) {
				continue;
			}
			$name = strtolower($name);
			if ($name === 'meta') {
				$tags[] = [$lt, $scan - $lt];
			} elseif (in_array($name, ['script', 'style', 'textarea', 'title'], true)) {
				$end = $this->findRawTextEnd($html, $name, $scan);
				if ($end === null) {
					break;
				}
				$scan = $end;
			}
		}
		return $tags;
	}

	/**
	 * Run one parse / redact / serialize cycle over the document.
	 *
	 * @param bool $stashRawText hold <script>/<style> bodies out of the DOM
	 * @param bool $unparsable set when the document cannot be parsed in full at all, so a
	 *   pass without stashing would not help either
	 *
	 * @return string|null null when the cycle could not be completed: the document did not
	 *   parse, serialization failed, or a stashed body did not survive the roundtrip
	 */
	private function redactRoundtrip(string $html, bool $stashRawText, bool &$unparsable = false): ?string {
		$rawTexts = [];
		$rawTextMarker = null;
		$parsable = $html;

		if ($stashRawText) {
			$rawTextMarker = self::makeMarker('SHVRAW', $html);
			if ($rawTextMarker === null) {
				return null;
			}
			$parsable = $this->stashRawTextBodies($html, $rawTextMarker, $rawTexts);
		}

		// Parse with DOMDocument (tolerate real-world HTML)
		$dom = new \DOMDocument();
		libxml_use_internal_errors(true);
		libxml_clear_errors();

		// Prefix to force UTF-8 (stripped again after saveHTML)
		$loaded = $dom->loadHTML('<?xml encoding="utf-8" ?>' . $parsable, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

		// A fatal error means libxml stopped and dropped the rest of the document, while
		// loadHTML() still reports success. Two inputs do that on ordinary files: a void
		// element at the top level under NOIMPLIED (an HTML5 document that omits <html>,
		// a fragment with <hr>), and nesting deeper than 256 levels. The first parses in
		// full without NOIMPLIED, so only such a document is parsed again that way (and
		// gets <html>/<body> around it); every other one keeps its shape, unless blanks
		// between its top-level elements got lost (see withTopLevelBlanks()).
		if ($loaded && self::parseStoppedEarly()) {
			libxml_clear_errors();
			$dom = new \DOMDocument();
			$loaded = $dom->loadHTML('<?xml encoding="utf-8" ?>' . $parsable, LIBXML_HTML_NODEFDTD);

			// The second needs PARSEHUGE, which lifts the depth limit, and with it the bound
			// on what an end tag costs: libxml looks through every open element for each end
			// tag (and each <body> start tag), so a deep run of start tags followed by end tags
			// that close none of them ("<b>" x n, "</i>" x n) takes time in n squared — 10 s
			// for 560 KB. So it is only
			// used where that product stays small (see HUGE_PARSE_BUDGET).
			$tooCostly = false;
			if ($loaded && self::parseStoppedEarly()) {
				libxml_clear_errors();
				// A document nested past MAX_DOM_DEPTH is turned away after the parse below
				// anyway, so the nesting is estimated first and such a document is not given
				// a full parse with no depth limit at all.
				$tooCostly = self::hugeParseCost($parsable) > self::HUGE_PARSE_BUDGET
					|| $this->nestingExceeds($parsable, self::MAX_DOM_DEPTH);
				if (!$tooCostly) {
					$this->unlimitedParses++;
					$dom = new \DOMDocument();
					$loaded = $dom->loadHTML('<?xml encoding="utf-8" ?>' . $parsable, LIBXML_HTML_NODEFDTD | LIBXML_PARSEHUGE);
				}
			}

			// Still cut off, too costly to parse in full, or deeper than the recursive walks
			// below should go: serving a partial DOM is what this is here to prevent, so the
			// caller falls back instead.
			if ($loaded && ($tooCostly || self::parseStoppedEarly() || self::deeperThan($dom, self::MAX_DOM_DEPTH))) {
				$unparsable = true;
				$loaded = false;
			}
		} elseif ($loaded) {
			$dom = self::withTopLevelBlanks($dom, $parsable);
		}
		libxml_clear_errors();

		if (!$loaded || $dom->childNodes->length === 0) {
			return null;
		}

		// LIBXML_HTML_NOIMPLIED can leave multiple top-level siblings;
		// walk all of them so content after <script>/<style> is still redacted.
		$this->foreignContentBrokenOut = false;
		$this->afterPlaintext = false;
		$this->afterFrameset = false;
		$this->framesetNotOk = false;
		$this->framesetSignalsLost = false;
		$this->insideCertainTextElement = false;
		$this->insideTemplate = false;
		$this->stashMarker = $rawTextMarker;
		$this->stashBodies = $rawTexts;
		$this->stashInlined = [];
		try {
			foreach (iterator_to_array($dom->childNodes) as $child) {
				$this->redactNode($child);
			}
		} catch (\UnexpectedValueException $e) {
			// A stashed body could not be put back where it has to be redacted.
			return null;
		} finally {
			$inlined = $this->stashInlined;
			$this->stashMarker = null;
			$this->stashBodies = [];
			$this->stashInlined = [];
		}

		// Save; note: may not perfectly roundtrip all HTML5 but sufficient for preview.
		// The collision check uses the original $html: it is a superset of everything that
		// can still surface in the output, and the two marker prefixes cannot overlap.
		$out = $this->saveHtmlPreservingNonAscii($dom, $html);
		if ($out === null) {
			return null;
		}

		// Remove the encoding PI used only for loadHTML (must not appear in previews)
		$out = str_replace('<?xml encoding="utf-8" ?>', '', $out);

		if ($rawTexts === []) {
			return $out;
		}

		// Restored after the PI is gone, so a script that spells that PI out keeps it.
		// A body redactNode() already put back into the document (see inlineStashedBodies())
		// must not come back a second time, and every other one exactly once.
		$restored = 0;
		$out = $this->restoreRawTextBodies($out, (string)$rawTextMarker, array_diff_key($rawTexts, $inlined), $restored);
		if ($restored + count($inlined) !== count($rawTexts) || str_contains($out, (string)$rawTextMarker)) {
			return null;
		}
		return $out;
	}

	/**
	 * $dom, or the same document parsed with <html>/<body> around it when $dom lost blanks
	 * between its top-level elements.
	 *
	 * Under NOIMPLIED libxml has no parent to put such a blank in and drops it, so
	 * "<b>a</b> <b>b</b>" came out as "ab". The second parse is the one redactRoundtrip()
	 * already uses for a fragment with a top-level void element. libxml may read a document
	 * differently that way (it drops a late <body> with its attributes, and opens the <body>
	 * inside a <noframes>, which then takes in all that follows; it joins the text on both
	 * sides of a stray </p>, where "ID" in front of a phone number hides the number from the
	 * rules), so the second tree is only taken when it is the first one plus the wrapper and
	 * blanks: redactNode() then judges every node as it would have before. A <frameset> keeps
	 * the first tree too, as a <body> in front of it would make the browser ignore it.
	 */
	private static function withTopLevelBlanks(\DOMDocument $dom, string $source): \DOMDocument {
		if ($dom->childElementCount < 2 || $dom->getElementsByTagName('frameset')->length > 0) {
			return $dom;
		}
		libxml_clear_errors();
		$wrapped = new \DOMDocument();
		if (!$wrapped->loadHTML('<?xml encoding="utf-8" ?>' . $source, LIBXML_HTML_NODEFDTD) || self::parseStoppedEarly()) {
			return $dom;
		}
		if (self::elementText($wrapped) === self::elementText($dom)) {
			return $dom;
		}
		$outline = hash_init('sha256');
		self::hashOutline($dom, $outline);
		$wrappedOutline = hash_init('sha256');
		self::hashOutline($wrapped, $wrappedOutline);
		return hash_final($outline) === hash_final($wrappedOutline) ? $wrapped : $dom;
	}

	/** Text of the elements of $dom in document order, without the blanks around it all. */
	private static function elementText(\DOMDocument $dom): string {
		$text = '';
		foreach ($dom->childNodes as $child) {
			if ($child->nodeType === XML_ELEMENT_NODE || $child->nodeType === XML_TEXT_NODE) {
				$text .= $child->textContent;
			}
		}
		return trim($text, " \t\r\n");
	}

	/**
	 * Feed everything below $node to $hash, except blanks between and around the texts and the
	 * elements libxml adds by itself at the top: <html>, <head>, <body>, and the <p> it opens
	 * around bare text. Those count when they carry attributes, as then the document wrote
	 * them. NUL bytes, which redact() has removed from the document, keep the nodes apart: the
	 * rules run over each text by itself, so two texts are not the same as one.
	 */
	private static function hashOutline(\DOMNode $node, \HashContext $hash, bool $atTop = true): void {
		for ($child = $node->firstChild; $child !== null; $child = $child->nextSibling) {
			$type = $child->nodeType;
			if ($type === XML_TEXT_NODE) {
				$text = trim($child->nodeValue ?? '', " \t\r\n");
				if ($text !== '') {
					hash_update($hash, "\0" . $type . "\0" . $text . "\0");
				}
			} elseif ($type !== XML_ELEMENT_NODE) {
				hash_update($hash, "\0" . $type . "\0" . ($child->nodeValue ?? '') . "\0");
			} else {
				/** @var \DOMElement $child */
				$name = $child->nodeName;
				$hasAttributes = $child->hasAttributes();
				if ($atTop && !$hasAttributes && in_array($name, ['html', 'head', 'body', 'p'], true)) {
					self::hashOutline($child, $hash);
					continue;
				}
				hash_update($hash, "\0<" . $name);
				if ($hasAttributes) {
					foreach ($child->attributes as $attribute) {
						hash_update($hash, "\0" . $attribute->nodeName . "\0" . $attribute->nodeValue);
					}
				}
				hash_update($hash, "\0>");
				self::hashOutline($child, $hash, false);
				hash_update($hash, "\0/");
			}
		}
	}

	/**
	 * Deepest element nesting the recursive DOM walks are given. libxml's own default stops
	 * at 256; PARSEHUGE lifts that without any bound, and a 5 MiB upload of nested tags
	 * would then take the PHP recursion of redactNode() and maskNonAscii() down with it.
	 */
	private const MAX_DOM_DEPTH = 4096;

	/**
	 * Largest hugeParseCost() a document may have to be parsed with PARSEHUGE: about half a
	 * second of libxml time at worst on a current machine. A document over it that libxml
	 * cannot parse within its default depth goes to the text fallback instead.
	 */
	private const HUGE_PARSE_BUDGET = 400_000_000;

	/**
	 * Parses this instance has run with PARSEHUGE. Read by the tests only, so they can tell
	 * a document turned away before that parse from one turned away after it (both end in
	 * the same text fallback).
	 */
	private int $unlimitedParses = 0;

	/**
	 * Upper bound on the open elements libxml walks through while parsing $html without a
	 * depth limit: start tags (each can leave one more element open) times the tags that
	 * look through all of them, which are end tags and <body> start tags (libxml checks
	 * each for a <body> already open). Counted on the bytes, in any case, so no construct
	 * can hide a tag from it.
	 */
	private static function hugeParseCost(string $html): int {
		$endTags = substr_count($html, '</');
		$startTags = substr_count($html, '<') - $endTags;
		$bodyStartTags = substr_count(strtolower($html), '<body');
		return $startTags * ($endTags + $bodyStartTags);
	}

	/**
	 * Elements taken to add no depth: libxml's empty elements, plus the HTML5 void elements
	 * some libxml versions still open, which only errs towards a lower estimate.
	 */
	private const VOID_ELEMENTS = [
		'area', 'base', 'basefont', 'bgsound', 'br', 'col', 'embed', 'frame', 'hr', 'img',
		'input', 'isindex', 'keygen', 'link', 'meta', 'param', 'source', 'track', 'wbr',
	];

	/**
	 * libxml's end tag priorities: an end tag closes the elements above its own start tag
	 * only when none of them has a higher priority than it; otherwise it is ignored.
	 */
	private const END_TAG_PRIORITY = [
		'div' => 150, 'td' => 160, 'th' => 160, 'tr' => 170, 'thead' => 180, 'tbody' => 180,
		'tfoot' => 180, 'table' => 190, 'head' => 200, 'body' => 200, 'html' => 220,
	];
	private const DEFAULT_END_TAG_PRIORITY = 100;

	/**
	 * Elements a start tag closes while one of them is the current element, keyed by the
	 * start tag: libxml's htmlStartClose table (2.11), as space-separated names.
	 */
	private const CLOSED_BY_START_TAG = [
		'a' => 'a head',
		'abbr' => 'head',
		'acronym' => 'head',
		'address' => 'head p ul',
		'b' => 'head',
		'bdo' => 'head',
		'big' => 'head',
		'blockquote' => 'head p',
		'body' => 'head link p style title',
		'br' => 'head',
		'caption' => 'p',
		'center' => 'b font head i p',
		'cite' => 'head',
		'code' => 'head',
		'col' => 'caption col p',
		'colgroup' => 'caption col colgroup p',
		'dd' => 'address dir dt head listing menu p pre xmp',
		'dfn' => 'head',
		'dir' => 'head p',
		'div' => 'head p',
		'dl' => 'address dir dt head listing menu p pre xmp',
		'dt' => 'address dd dir head listing menu p pre xmp',
		'em' => 'head',
		'fieldset' => 'a h1 h2 h3 h4 h5 h6 head legend listing p pre xmp',
		'font' => 'head',
		'form' => 'address dir dl form h1 h2 h3 h4 h5 h6 head hr listing menu ol p pre ul xmp',
		'frameset' => 'head link p style title',
		'h1' => 'head p',
		'h2' => 'head p',
		'h3' => 'head p',
		'h4' => 'head p',
		'h5' => 'head p',
		'h6' => 'head p',
		'head' => 'p',
		'hr' => 'head p',
		'i' => 'head',
		'iframe' => 'head',
		'img' => 'head',
		'kbd' => 'head',
		'li' => 'address dl h1 h2 h3 h4 h5 h6 head li listing p pre xmp',
		'listing' => 'head p',
		'map' => 'head',
		'menu' => 'head p ul',
		'noscript' => 'script',
		'ol' => 'head p',
		'optgroup' => 'option',
		'option' => 'option',
		'p' => 'b big h1 h2 h3 h4 h5 h6 head i p s small strike tt u',
		'pre' => 'head p ul',
		'q' => 'head',
		's' => 'head',
		'samp' => 'head',
		'small' => 'head',
		'span' => 'head',
		'strike' => 'head',
		'strong' => 'head',
		'sub' => 'head',
		'sup' => 'head',
		'table' => 'a h1 h2 h3 h4 h5 h6 head listing p pre xmp',
		'tbody' => 'caption col colgroup p tbody td tfoot th thead tr',
		'td' => 'a b font i p span td th u',
		'tfoot' => 'caption col colgroup p tbody td th thead tr',
		'th' => 'a b font i p span td th u',
		'thead' => 'caption col colgroup',
		'title' => 'p',
		'tr' => 'caption col colgroup p td th tr',
		'tt' => 'head',
		'u' => 'head',
		'ul' => 'address dir head listing menu p pre xmp',
		'var' => 'head',
		'xmp' => 'head p',
	];

	/**
	 * Whether elements in $html would be nested more than $limit levels deep, estimated from
	 * the tags the way libxml opens and closes them: void and self-closed elements add no
	 * level, an end tag closes up to its own start tag unless a higher-priority element is in
	 * between, a start tag first closes what libxml's start tag table says it closes, a
	 * misplaced <html>/<head>/<body> is dropped, text outside any element gets an implied <p>,
	 * and <script>/<style> bodies are text. The <html> and <body> libxml adds itself are not
	 * counted, so the estimate stays a level or two under libxml's depth (the check after
	 * the parse still applies). Stops as soon as the limit is passed, so a deep document
	 * costs only the tags up to that point.
	 */
	private function nestingExceeds(string $html, int $limit): bool {
		$stack = [];
		// Stack positions of the open elements per name, and of the open elements with a
		// raised end tag priority per priority, so that an end tag finds both in constant time.
		$positions = [];
		$raised = [];
		// Misplaced <html>/<head>/<body> start tags dropped so far.
		$dropped = 0;
		// Whether libxml has opened a <body> of its own for the content so far.
		$impliedBody = false;
		$scan = 0;

		while (($lt = strpos($html, '<', $scan)) !== false) {
			// Text where no element can hold it gets a <p> opened around it by libxml.
			$top = $stack === [] ? null : $stack[count($stack) - 1];
			if ((($top === null && !$impliedBody) || $top === 'html' || $top === 'head')
				&& strspn($html, " \t\r\n", $scan, $lt - $scan) < $lt - $scan) {
				while ($stack !== [] && str_contains(' ' . self::CLOSED_BY_START_TAG['p'] . ' ', ' ' . $stack[count($stack) - 1] . ' ')) {
					self::popOpenElement($stack, $positions, $raised);
				}
				$positions['p'][] = count($stack);
				$stack[] = 'p';
				$impliedBody = true;
			}

			$token = $this->readTag($html, $lt);
			if ($token === null) {
				break;
			}
			[$name, $isEndTag, $scan] = $token;
			if ($name === null) {
				continue;
			}
			$name = strtolower($name);

			if ($isEndTag) {
				if ($name === 'html' || $name === 'head' || $name === 'body') {
					// The end tag of a dropped start tag is dropped with it.
					if ($dropped > 0) {
						$dropped--;
						continue;
					}
					// libxml opens <html> and <body> itself when the document leaves them out,
					// at the bottom of the stack, so their end tags close everything.
					if (!isset($positions[$name]) && $name !== 'head') {
						while ($stack !== []) {
							self::popOpenElement($stack, $positions, $raised);
						}
						$impliedBody = false;
						continue;
					}
				}
				if (!isset($positions[$name])) {
					continue;
				}
				$own = $positions[$name][count($positions[$name]) - 1];
				$priority = self::END_TAG_PRIORITY[$name] ?? self::DEFAULT_END_TAG_PRIORITY;
				$blocked = false;
				foreach ($raised as $raisedPriority => $at) {
					if ($raisedPriority > $priority && $at[count($at) - 1] > $own) {
						$blocked = true;
						break;
					}
				}
				if ($blocked) {
					continue;
				}
				while (count($stack) > $own) {
					self::popOpenElement($stack, $positions, $raised);
				}
				continue;
			}

			$closes = ' ' . (self::CLOSED_BY_START_TAG[$name] ?? '') . ' ';
			while ($stack !== [] && str_contains($closes, ' ' . $stack[count($stack) - 1] . ' ')) {
				self::popOpenElement($stack, $positions, $raised);
			}
			// A misplaced <html>/<head>/<body> is dropped (it still closed what it closes).
			if (($name === 'html' && ($stack !== [] || $impliedBody))
				|| ($name === 'head' && $stack !== [] && $stack !== ['html'])
				|| ($name === 'body' && (isset($positions['body']) || $impliedBody))) {
				$dropped++;
				continue;
			}
			if (!in_array($name, ['html', 'head', 'body', 'title', 'meta', 'link', 'base', 'script', 'style'], true)) {
				$impliedBody = true;
			}
			if (in_array($name, self::VOID_ELEMENTS, true)) {
				continue;
			}
			// "/>" closes the element unless the "/" belongs to an unquoted attribute value,
			// which libxml reads up to the ">" ("<b x=a/>" stays open, and so does "<b x=/>",
			// whose value is the "/" itself).
			$tag = substr($html, $lt, $scan - $lt);
			if (str_ends_with($tag, '/>') && preg_match('#=\s*[^\s"\'>][^\s>]*>$#', $tag) !== 1) {
				continue;
			}
			if ($name === 'script' || $name === 'style') {
				$end = $this->findRawTextEnd($html, $name, $scan);
				if ($end === null) {
					break;
				}
				$scan = $end;
				continue;
			}

			$at = count($stack);
			$stack[] = $name;
			$positions[$name][] = $at;
			$priority = self::END_TAG_PRIORITY[$name] ?? self::DEFAULT_END_TAG_PRIORITY;
			if ($priority > self::DEFAULT_END_TAG_PRIORITY) {
				$raised[$priority][] = $at;
			}
			if (count($stack) > $limit) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param list<string> $stack
	 * @param array<string, list<int>> $positions
	 * @param array<int, list<int>> $raised
	 */
	private static function popOpenElement(array &$stack, array &$positions, array &$raised): void {
		$name = array_pop($stack);
		array_pop($positions[$name]);
		if ($positions[$name] === []) {
			unset($positions[$name]);
		}
		$priority = self::END_TAG_PRIORITY[$name] ?? self::DEFAULT_END_TAG_PRIORITY;
		if ($priority > self::DEFAULT_END_TAG_PRIORITY) {
			array_pop($raised[$priority]);
			if ($raised[$priority] === []) {
				unset($raised[$priority]);
			}
		}
	}

	/** Whether the last parse ended in a fatal libxml error, i.e. stopped part-way. */
	private static function parseStoppedEarly(): bool {
		foreach (libxml_get_errors() as $error) {
			if ($error->level === LIBXML_ERR_FATAL) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether any node of the tree sits more than $limit levels below $root. Walked through
	 * the sibling and parent links, so it needs neither recursion nor a stack.
	 */
	private static function deeperThan(\DOMNode $root, int $limit): bool {
		$node = $root;
		$depth = 0;
		while (true) {
			if ($node->firstChild !== null) {
				$node = $node->firstChild;
				if (++$depth > $limit) {
					return true;
				}
				continue;
			}
			while (!$node->isSameNode($root) && $node->nextSibling === null) {
				$node = $node->parentNode;
				$depth--;
			}
			if ($node->isSameNode($root)) {
				return false;
			}
			$node = $node->nextSibling;
		}
	}

	/**
	 * Build an ASCII placeholder prefix that content in $source cannot impersonate.
	 *
	 * It is randomised rather than derived from the document on purpose: a fixed prefix
	 * could be smuggled in entity-encoded ("&#83;HV..." parses to the literal marker text,
	 * which a scan of the source string cannot see), and growing a marker until it no
	 * longer occurs is quadratic in the document size — both were reachable from a
	 * crafted upload. An unpredictable marker makes the collision unconstructible.
	 *
	 * @return string|null null when no free candidate was found (caller falls back to text mode)
	 */
	private static function makeMarker(string $prefix, string $source): ?string {
		for ($attempt = 0; $attempt < 5; $attempt++) {
			$candidate = $prefix . bin2hex(random_bytes(8));
			if (!str_contains($source, $candidate)) {
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * Replace every <script>/<style> body with an ASCII placeholder.
	 *
	 * The document has to be walked the way a tokenizer would rather than searched for the
	 * bytes "<script": that sequence also occurs where HTML5 starts no element at all — in a
	 * comment ("<!-- <script> tags removed for the export -->"), in an attribute value
	 * ("<div data-tpl=\"<style>.x{}\">"), or in <textarea>/<title> text. Stashing from such a
	 * position hands a span of the document back into the output unparsed, which skips
	 * redaction over everything in it. So tags are consumed whole (their attribute values are
	 * never looked into) and comment-like constructs are stepped over.
	 *
	 * Scanned by hand rather than with one expression for a second reason: a lazy body
	 * pattern costs a full-document scan per start tag it cannot close, which a document full
	 * of unclosed <script> turns into a stall (or a silent PCRE backtrack-limit abort that
	 * would drop the protection exactly on the largest files).
	 *
	 * @param list<string> $bodies collected bodies, indexed by placeholder number
	 */
	private function stashRawTextBodies(string $html, string $marker, array &$bodies): string {
		$out = '';
		$emitted = 0;
		$scan = 0;

		while (($lt = strpos($html, '<', $scan)) !== false) {
			$token = $this->readTag($html, $lt);
			if ($token === null) {
				// A construct that never closes. Where it ends decides where every following
				// element sits, so guessing here is what produced the bypass described above.
				break;
			}

			[$name, $isEndTag, $scan] = $token;
			if ($name === null || $isEndTag) {
				continue;
			}

			$name = strtolower($name);
			if ($name === 'plaintext') {
				// Everything after it is text to the end of the document.
				break;
			}
			if ($name === 'svg' || $name === 'math') {
				// Inside foreign content <script>/<style> bodies are markup, not raw text,
				// so nothing in there is stashed. A self-closed one holds nothing; a "/" that
				// may belong to an unquoted attribute value ("<svg x=a/>") is not taken as
				// self-closing, which errs towards stashing less.
				if (preg_match('#(?:^<[a-zA-Z]+|[\s"\'])/$#', substr($html, $lt, $scan - $lt - 1)) === 1) {
					continue;
				}
				$foreignEnd = $this->findForeignEnd($html, $name, $scan);
				if ($foreignEnd === null) {
					break;
				}
				$scan = $foreignEnd;
				continue;
			}
			$isRawText = $name === 'script' || $name === 'style';
			if (!$isRawText && !in_array($name, self::TEXT_ONLY_ELEMENTS, true)) {
				continue;
			}

			// Everything up to this element's own end tag is text, not markup.
			$bodyStart = $scan;
			$bodyEnd = $this->findRawTextEnd($html, $name, $bodyStart);
			if ($bodyEnd === null) {
				// HTML5 runs an unclosed body to the end of the document. Stashing that far
				// would exempt the whole tail from redaction, and there would be no end tag
				// to hand it back at either, so scanning stops and libxml keeps the tail.
				break;
			}
			$scan = $bodyEnd;

			// The text-only elements are only skipped, never stashed: the point is that a
			// "<script" written inside them is not read as a start tag.
			if (!$isRawText || $bodyEnd === $bodyStart) {
				continue;
			}

			$bodies[] = substr($html, $bodyStart, $bodyEnd - $bodyStart);
			// Trailing "E" terminates the index so following digits stay literal.
			$out .= substr($html, $emitted, $bodyStart - $emitted)
				. $marker . (count($bodies) - 1) . 'E';
			$emitted = $bodyEnd;
		}

		return $out . substr($html, $emitted);
	}

	/**
	 * Read whatever construct starts at the "<" on offset $lt.
	 *
	 * @return array{0: ?string, 1: bool, 2: int}|null tag name (null when the construct opens
	 *   no element), whether it is an end tag, and the offset just past the construct;
	 *   null when the construct never closes
	 */
	private function readTag(string $html, int $lt): ?array {
		$next = $html[$lt + 1] ?? '';

		if ($next === '!' || $next === '?') {
			// Comments, doctypes, and the bogus comments browsers make of "<![CDATA[" runs and
			// of processing instructions all end without opening an element.
			if (substr($html, $lt, 4) === '<!--') {
				$end = strpos($html, '-->', $lt + 4);
				return $end === false ? null : [null, false, $end + 3];
			}
			$end = strpos($html, '>', $lt + 2);
			return $end === false ? null : [null, false, $end + 1];
		}

		// A quoted attribute value may contain ">", so the tag is consumed with an unrolled
		// quote-aware loop instead of a plain [^>]* run. Anchored at $lt.
		$isTagStart = $next === '/' || ($next !== '' && ctype_alpha($next));
		if (preg_match('#<(/?)([a-zA-Z][^\s/>]*)[^>"\']*(?:(?:"[^"]*"|\'[^\']*\')[^>"\']*)*>#A', $html, $m, 0, $lt) !== 1) {
			// A lone "<" is ordinary text; a tag whose ">" never arrives is unresolvable.
			return $isTagStart ? null : [null, false, $lt + 1];
		}

		return [$m[2], $m[1] === '/', $lt + strlen($m[0])];
	}

	/**
	 * Elements whose content the browser reads as text, so a "<script" or "<style" written
	 * inside them starts nothing. <noscript> is one because the preview runs with scripting
	 * enabled (the sandbox allows scripts).
	 */
	private const TEXT_ONLY_ELEMENTS = ['textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript'];

	/**
	 * Offset just past the end tag that closes the <svg> or <math> whose start tag ended at
	 * $from, or null when it is never closed.
	 *
	 * Tags are read the same way as outside, so attribute values and comments are stepped
	 * over, and nested elements of the same name are counted. CDATA sections are real in
	 * foreign content and are stepped over whole.
	 */
	private function findForeignEnd(string $html, string $tag, int $from): ?int {
		$depth = 1;
		$scan = $from;
		while (($lt = strpos($html, '<', $scan)) !== false) {
			if (substr_compare($html, '<![CDATA[', $lt, 9) === 0) {
				$end = strpos($html, ']]>', $lt + 9);
				if ($end === false) {
					return null;
				}
				$scan = $end + 3;
				continue;
			}
			$token = $this->readTag($html, $lt);
			if ($token === null) {
				return null;
			}
			[$name, $isEndTag, $scan] = $token;
			if ($name === null || strtolower($name) !== $tag) {
				continue;
			}
			if ($isEndTag) {
				if (--$depth === 0) {
					return $scan;
				}
			} elseif (preg_match('#(?:^<[a-zA-Z]+|[\s"\'])/$#', substr($html, $lt, $scan - $lt - 1)) !== 1) {
				$depth++;
			}
		}
		return null;
	}

	/**
	 * Offset where a raw-text body ends, or null when the element is never closed.
	 *
	 * Follows the HTML5 rule that only this element's own end tag ends the body, so "</div>"
	 * in a string literal is body text — that difference from libxml is the whole point of
	 * stashing. The tag name must be followed by a tag terminator, so "</styles" is text too.
	 */
	private function findRawTextEnd(string $html, string $tag, int $from): ?int {
		$needle = '</' . $tag;
		$at = $from;

		while (($at = stripos($html, $needle, $at)) !== false) {
			$next = $html[$at + strlen($needle)] ?? '>';
			if ($next === '>' || $next === '/' || preg_match('/\s/', $next) === 1) {
				return $at;
			}
			$at += strlen($needle);
		}

		return null;
	}

	/**
	 * @param list<string> $bodies
	 * @param int $restored set to the number of placeholders that were substituted; the caller
	 *   discards the whole pass unless it matches the number of bodies stashed
	 */
	private function restoreRawTextBodies(string $out, string $marker, array $bodies, int &$restored): string {
		$restored = 0;

		// One pass, so a restored body is never rescanned for further placeholders.
		return preg_replace_callback(
			'/' . $marker . '(\d+)E/',
			static function (array $m) use ($bodies, &$restored): string {
				if (!isset($bodies[(int)$m[1]])) {
					return $m[0];
				}
				$restored++;
				return $bodies[(int)$m[1]];
			},
			$out
		) ?? $out;
	}

	/**
	 * Serialize the document without letting libxml mangle non-ASCII content.
	 *
	 * DOMDocument::saveHTML() escapes every code point >= 0x80 as a decimal numeric
	 * character reference ("択" -> "&#25246;"), even though the document was loaded as
	 * UTF-8 (setting $dom->encoding does not change this). Browsers decode those inside
	 * markup, but not inside <script>/<style> bodies, so Japanese previews break visibly.
	 *
	 * Decoding the references back afterwards is not viable: a literal "&#8364;" written
	 * in the source is indistinguishable from an escaped one, and libxml passes invalid
	 * references inside raw-text elements straight through, where mb_chr() fails on them.
	 *
	 * So every run of non-ASCII bytes is swapped for an ASCII placeholder before
	 * serializing and restored afterwards. libxml then has nothing to escape, and the
	 * restored runs contain no HTML-significant characters, so no context needs quoting.
	 *
	 * @return string|null null when serialization failed (caller falls back to text mode)
	 */
	private function saveHtmlPreservingNonAscii(\DOMDocument $dom, string $source): ?string {
		$marker = self::makeMarker('SHVNA', $source);
		if ($marker === null) {
			return null;
		}

		$runs = [];
		$this->maskNonAscii($dom, $marker, $runs);

		$out = $dom->saveHTML();
		if ($out === false) {
			return null;
		}
		if ($runs === []) {
			return $out;
		}

		return preg_replace_callback(
			'/' . $marker . '(\d+)E/',
			static fn (array $m): string => isset($runs[(int)$m[1]])
				? self::reEncodeC1($runs[(int)$m[1]])
				: $m[0],
			$out
		);
	}

	/**
	 * Re-encode C1 code points (U+0080-U+009F) as numeric character references.
	 *
	 * These are unprintable controls in Unicode, but HTML5 requires parsers to map a
	 * numeric reference in that range to the corresponding Windows-1252 character — so
	 * "&#147;" renders as a curly quote, which is how Word and Outlook emit them.
	 * Restoring such a run as raw UTF-8 would render nothing at all, so the reference
	 * form (what libxml would have produced) is kept.
	 */
	private static function reEncodeC1(string $run): string {
		if (!str_contains($run, "\xC2")) {
			return $run;
		}
		return preg_replace_callback(
			'/\xC2([\x80-\x9F])/',
			static fn (array $m): string => '&#' . ord($m[1]) . ';',
			$run
		) ?? $run;
	}

	/**
	 * Replace non-ASCII runs in text, CDATA, comment nodes and attribute values with
	 * ASCII placeholders, collecting the original runs in $runs (indexed by position).
	 *
	 * Unlike redactNode() this deliberately descends into <script>/<style>: saveHTML()
	 * rewrites their attribute values too (a non-Latin media query comes back as numeric
	 * references, a non-Latin src percent-encoded). Their bodies never reach the document
	 * in the first place — stashRawTextBodies() holds those outside it.
	 *
	 * @param list<string> $runs
	 */
	private function maskNonAscii(\DOMNode $node, string $marker, array &$runs): void {
		if ($node->nodeType === XML_TEXT_NODE
			|| $node->nodeType === XML_CDATA_SECTION_NODE
			|| $node->nodeType === XML_COMMENT_NODE) {
			$value = $node->nodeValue ?? '';
			$masked = $this->maskNonAsciiString($value, $marker, $runs);
			if ($masked !== $value) {
				$node->nodeValue = $masked;
			}
			return;
		}

		if ($node->nodeType === XML_ELEMENT_NODE && $node->attributes !== null) {
			/** @var \DOMElement $node */
			foreach (iterator_to_array($node->attributes) as $attr) {
				/** @var \DOMAttr $attr */
				$masked = $this->maskNonAsciiString($attr->value, $marker, $runs);
				if ($masked !== $attr->value) {
					// setAttribute() stores the string literally; assigning to
					// DOMAttr::$value re-parses entity references instead, which decodes
					// "&#12354;" written by the author and drops the whole value when it
					// contains a bare "&".
					$node->setAttribute($attr->name, $masked);
				}
			}
		}

		foreach (iterator_to_array($node->childNodes) as $child) {
			$this->maskNonAscii($child, $marker, $runs);
		}
	}

	/**
	 * @param list<string> $runs
	 */
	private function maskNonAsciiString(string $value, string $marker, array &$runs): string {
		if ($value === '' || preg_match('/[\x80-\xFF]/', $value) !== 1) {
			return $value;
		}

		// Byte-based on purpose: a run stays intact regardless of whether the input is
		// valid UTF-8, and contains no ASCII (so no HTML-significant) characters.
		return preg_replace_callback(
			'/[\x80-\xFF]+/',
			static function (array $m) use ($marker, &$runs): string {
				$runs[] = $m[0];
				// Trailing "E" terminates the index so following digits stay literal.
				return $marker . (count($runs) - 1) . 'E';
			},
			$value
		) ?? $value;
	}

	/**
	 * Whether the current pass has met a breakout tag written in foreign content (see
	 * FOREIGN_BREAKOUT_TAGS), a foreign <script>/<style> body holding markup, which the
	 * browser reads as tags, or an HTML element read as text inside an integration point
	 * (see redactNode()). The browser closes the svg / math elements that libxml keeps
	 * open around a breakout tag, so from there on the end tags in the output close other
	 * elements in the browser than in libxml, and the namespace worked out from libxml's tree
	 * no longer holds for anything inside <svg> or <math>.
	 */
	private bool $foreignContentBrokenOut = false;

	/**
	 * Whether the current pass has met a <plaintext> element. The browser reads everything
	 * after its start tag as text, to the end of the document, so from there on comments,
	 * script / style bodies and attributes are shown as well.
	 */
	private bool $afterPlaintext = false;

	/**
	 * Whether the current pass has met a <frameset> element that the browser may let replace
	 * the body (see browserMayUseFrameset()). From there to the end of the document the
	 * browser ignores <script> and <style> tags, so their bodies are markup.
	 */
	private bool $afterFrameset = false;

	/**
	 * Whether the browser, reading the output, certainly ignores any <frameset> tag from here
	 * on: it has met text or a start tag that ends the HTML parser's frameset-ok state, which
	 * never comes back (see noteFramesetNotOk()).
	 */
	private bool $framesetNotOk = false;

	/**
	 * Whether the browser may read the output from here on differently from libxml's tree,
	 * so that text and tags in that tree no longer tell what the browser has met. Set where a
	 * raw-text body or a comment can end, or open something, at another place in the browser.
	 */
	private bool $framesetSignalsLost = false;

	/**
	 * Whether the walk is inside an HTML element that the browser certainly reads as text up
	 * to its own end tag (see enterTextElement()).
	 */
	private bool $insideCertainTextElement = false;

	/**
	 * Whether the walk is inside an HTML <template>. The browser keeps a <frameset> in there
	 * out of the document. What it meets in there does not count for a frameset after the
	 * template: a template in the head leaves the body unstarted, and before the body starts
	 * the browser uses a <frameset> whatever came before it.
	 */
	private bool $insideTemplate = false;

	/**
	 * Start tags after which the browser no longer lets a <frameset> replace the body: each
	 * starts the body, and sets the HTML parser's frameset-ok flag to "not ok". <input> counts
	 * unless its type is hidden.
	 */
	private const FRAMESET_NOT_OK_TAGS = [
		'body', 'pre', 'listing', 'li', 'dd', 'dt', 'button', 'applet', 'marquee', 'object',
		'table', 'area', 'br', 'embed', 'img', 'image', 'keygen', 'wbr', 'input', 'hr',
		'textarea', 'xmp', 'iframe', 'select',
	];

	/**
	 * The <script>/<style> bodies the current pass holds out of the document (see
	 * stashRawTextBodies()), their placeholder prefix, and the ones redactNode() has put back
	 * into the document because they sit where the browser may show them.
	 *
	 * @var list<string>
	 */
	private array $stashBodies = [];
	private ?string $stashMarker = null;
	/** @var array<int, true> */
	private array $stashInlined = [];

	/**
	 * Elements whose content the browser reads as text, so that comments, script / style
	 * bodies and attribute values libxml finds in there as markup are shown.
	 */
	private const SHOWN_AS_TEXT_ELEMENTS = ['textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript', 'plaintext'];

	/**
	 * @param string $parentNs namespace the browser gives $parent ('html', 'svg' or 'math')
	 * @param bool $insideForeignRoot $node has an <svg> or <math> ancestor
	 * @param bool $shownAsText $node sits inside an element the browser reads as text (see
	 *   SHOWN_AS_TEXT_ELEMENTS)
	 * @param bool $insideSelect $node has a <select> ancestor
	 */
	private function redactNode(\DOMNode $node, string $parentNs = 'html', ?\DOMElement $parent = null, bool $insideForeignRoot = false, bool $shownAsText = false, bool $insideSelect = false): void {
		$shownAsText = $shownAsText || $this->afterPlaintext;

		if ($node->nodeType === XML_TEXT_NODE) {
			$original = $node->nodeValue ?? '';
			// Text other than blanks ends the browser's frameset-ok state, unless it sits in an
			// element the browser reads as text.
			if (!$shownAsText && preg_match('/[^\t\n\f\r \x00]/', $original) === 1) {
				$this->noteFramesetNotOk();
			}
			$node->nodeValue = $this->redactText($original);
			return;
		}

		// Comments and processing instructions are not shown, except where the browser
		// reads them as text.
		if ($node->nodeType === XML_COMMENT_NODE || $node->nodeType === XML_PI_NODE) {
			// The browser also ends a comment at "--!>", where the rest of libxml's comment
			// becomes markup.
			if (!$shownAsText && $node->nodeType === XML_COMMENT_NODE && str_contains($node->nodeValue ?? '', '--!>')) {
				$this->framesetSignalsLost = true;
			}
			if ($shownAsText) {
				$original = $node->nodeValue ?? '';
				$redacted = $this->redactShownText($original);
				if ($redacted !== $original) {
					$node->nodeValue = $redacted;
				}
			}
			return;
		}

		if ($node->nodeType === XML_ELEMENT_NODE) {
			/** @var \DOMElement $node */
			$tag = strtolower($node->tagName);
			if (!self::followsHtmlRules($node, $parent, $parentNs) && self::isBreakoutTag($node)) {
				$this->foreignContentBrokenOut = true;
			}
			$ns = self::foreignNamespaceOf($node, $parent, $parentNs);

			if ($tag === 'plaintext') {
				$this->afterPlaintext = true;
			}
			if ($tag === 'frameset' && !$this->afterFrameset && $this->browserMayUseFrameset($ns, $shownAsText)) {
				$this->afterFrameset = true;
			}
			if (!$shownAsText && !$insideForeignRoot && in_array($tag, self::FRAMESET_NOT_OK_TAGS, true)
				&& !($tag === 'input' && strtolower($node->getAttribute('type')) === 'hidden')) {
				$this->noteFramesetNotOk();
			}
			// An HTML element read as text inside an integration point ends at the first end
			// tag of its name, which libxml may read as the end of a nested element of that
			// name. The end tags after it then close outer svg / math elements in the browser,
			// so libxml's tree stops matching the browser's, as after a breakout tag.
			if ($insideForeignRoot && $ns === 'html' && in_array($tag, self::SHOWN_AS_TEXT_ELEMENTS, true)) {
				$this->foreignContentBrokenOut = true;
			}

			// Do not mangle content of script/style to avoid breaking functional HTML previews
			if (in_array($tag, ['script', 'style'], true)) {
				// In a select the browser ignores a <style> tag and keeps its body as text, and
				// after a frameset it ignores both tags.
				// There the body is HTML markup for the browser, unless the element itself sits
				// where everything is shown as text.
				$readAsMarkup = !$shownAsText && (($insideSelect && $tag === 'style') || $this->afterFrameset);
				$asText = $shownAsText || $readAsMarkup;
				$foreign = $ns !== 'html' || ($insideForeignRoot && $this->foreignContentBrokenOut);
				// In an HTML script body, a "<!--" (with a "<script" after it) can make the browser
				// read past the first "</script>", over what libxml has after the element.
				if ($tag === 'script' && !$asText && !$foreign && str_contains($this->rawTextBody($node), '<!--')) {
					$this->framesetSignalsLost = true;
				}
				if ($asText || $foreign) {
					$this->redactRawTextBody($node, $foreign, $asText, $readAsMarkup);
				}
				return;
			}

			// Where the browser shows the tag as text, every attribute value is shown.
			if ($shownAsText) {
				foreach (iterator_to_array($node->attributes) as $attribute) {
					/** @var \DOMAttr $attribute */
					$new = $this->redactText($attribute->value, true);
					if ($new !== $attribute->value) {
						$node->setAttribute($attribute->nodeName, $new);
					}
				}
			}

			// Redact common places where secrets leak in attributes
			$attrs = ['href', 'src', 'data-src', 'data-href', 'data-url', 'value', 'title', 'alt', 'placeholder', 'label'];
			foreach ($attrs as $attr) {
				if ($node->hasAttribute($attr)) {
					$val = $node->getAttribute($attr);
					$new = $this->redactText($val, true);
					if ($new !== $val) {
						$node->setAttribute($attr, $new);
					}
				}
			}

			// Recurse
			$entersTextElement = !$shownAsText && in_array($tag, self::SHOWN_AS_TEXT_ELEMENTS, true);
			$outerTextElement = $this->insideCertainTextElement;
			$outerTemplate = $this->insideTemplate;
			if ($entersTextElement) {
				$this->insideCertainTextElement = $this->enterTextElement($node, $tag, $insideForeignRoot);
			}
			if ($tag === 'template' && !$shownAsText && !$insideForeignRoot) {
				$this->insideTemplate = true;
			}
			$insideForeignRoot = $insideForeignRoot || $tag === 'svg' || $tag === 'math';
			$shownAsText = $shownAsText || in_array($tag, self::SHOWN_AS_TEXT_ELEMENTS, true);
			// A template holds content of its own, where a <style> is a style again.
			$insideSelect = ($insideSelect || $tag === 'select') && $tag !== 'template';
			foreach (iterator_to_array($node->childNodes) as $child) {
				$this->redactNode($child, $ns, $node, $insideForeignRoot, $shownAsText, $insideSelect);
			}
			$this->insideCertainTextElement = $outerTextElement;
			$this->insideTemplate = $outerTemplate;
		}
	}

	/**
	 * Note text or a start tag after which the browser ignores <frameset>, as long as libxml's
	 * tree still tells what the browser meets.
	 */
	private function noteFramesetNotOk(): void {
		if (!$this->framesetSignalsLost && !$this->foreignContentBrokenOut && !$this->insideTemplate) {
			$this->framesetNotOk = true;
		}
	}

	/**
	 * Whether the browser may let a <frameset> element of libxml's tree replace the body, so
	 * that from there on it ignores <script> and <style> tags. It does not where it has already
	 * met text or one of FRAMESET_NOT_OK_TAGS, inside a template, inside svg / math, where the
	 * frameset is a foreign element, and inside an element it reads as text, where the tag is
	 * text. When that cannot be told, the frameset counts as used.
	 *
	 * @param string $ns namespace worked out for the frameset (see foreignNamespaceOf())
	 * @param bool $shownAsText the frameset sits inside an element in SHOWN_AS_TEXT_ELEMENTS
	 *   or after <plaintext>
	 */
	private function browserMayUseFrameset(string $ns, bool $shownAsText): bool {
		if ($this->framesetNotOk) {
			return false;
		}
		if ($this->foreignContentBrokenOut) {
			return true;
		}
		if ($ns !== 'html' || ($this->insideTemplate && !$this->framesetSignalsLost)) {
			return false;
		}
		return !($shownAsText && $this->insideCertainTextElement);
	}

	/**
	 * Called on an element in SHOWN_AS_TEXT_ELEMENTS that no such element encloses. Returns
	 * whether the browser reads everything libxml has inside it as text: an HTML element
	 * outside svg / math, whose end tag the browser does not meet early. The browser ends it
	 * at the first "</" and its name, which libxml can have inside it in a nested element of
	 * that name, a comment, an attribute value or a script / style body. Where it may end
	 * early, what libxml has after that is markup for the browser, and libxml's tree no longer
	 * tells what the browser meets.
	 */
	private function enterTextElement(\DOMElement $element, string $tag, bool $insideForeignRoot): bool {
		if ($insideForeignRoot || $this->foreignContentBrokenOut) {
			return false;
		}
		if ($this->mayEndEarly($element, '</' . $tag)) {
			$this->framesetSignalsLost = true;
			return false;
		}
		return true;
	}

	/**
	 * Whether anything inside $element can put $endTag into the output: an element of the
	 * same name, or the text of a node or an attribute value (stashed bodies included).
	 */
	private function mayEndEarly(\DOMElement $element, string $endTag): bool {
		$name = substr($endTag, 2);
		foreach ($element->childNodes as $child) {
			if ($child instanceof \DOMElement) {
				if (strtolower($child->tagName) === $name || $this->mayEndEarly($child, $endTag)) {
					return true;
				}
				foreach ($child->attributes as $attribute) {
					if (stripos($attribute->value, $endTag) !== false) {
						return true;
					}
				}
			} elseif (stripos($this->withStashedBodies($child->nodeValue ?? ''), $endTag) !== false) {
				return true;
			}
		}
		return false;
	}

	/** The text of a <script>/<style> element as it goes out, stashed bodies included. */
	private function rawTextBody(\DOMElement $element): string {
		$body = '';
		foreach ($element->childNodes as $child) {
			$body .= $this->withStashedBodies($child->nodeValue ?? '');
		}
		return $body;
	}

	/** $text with the stashed bodies its placeholders stand for, without noting them as put back. */
	private function withStashedBodies(string $text): string {
		if ($this->stashMarker === null || !str_contains($text, $this->stashMarker)) {
			return $text;
		}
		return self::scanned(preg_replace_callback(
			'/' . $this->stashMarker . '(\d+)E/',
			fn (array $m): string => $this->stashBodies[(int)$m[1]] ?? $m[0],
			$text
		));
	}

	/**
	 * Redact the body of a <script>/<style> that the browser may not read as raw text.
	 *
	 * $foreign: it sits inside <svg> or <math>, in the SVG or MathML namespace or where that
	 * cannot be told any more (see $foreignContentBrokenOut). There the browser reads the
	 * body as markup: a "<p>" in it is an HTML element that breaks out of the <svg>/<math>
	 * and is shown, and the elements it opens can stay open after the svg / math has ended,
	 * so that what follows lands in svg in the browser. libxml keeps the same bytes as the
	 * text of the element. So a body that holds markup is served as escaped text: nothing in
	 * it opens an element any more. Character references are decoded first, as the browser
	 * does in that markup, and the rules run over the result, so what it shows is redacted.
	 * A body that opens no tag outside its CDATA sections cannot show anything and stays as
	 * written, like every other script/style body.
	 *
	 * $asText: it sits where the browser shows it as text (inside an element in
	 * SHOWN_AS_TEXT_ELEMENTS, after <plaintext>, a <style> in a <select>, or after a
	 * <frameset>), so the body is redacted like text (see redactShownText()).
	 *
	 * $readAsMarkup: the browser ignores the tag and reads the body as HTML markup (a <style>
	 * in a <select>, a <script>/<style> after a <frameset>). A "<textarea>" in it would show
	 * everything after it as text, comments and attributes included, and a "<!--" would hide
	 * markup up to a "-->" that libxml reads inside a later script body. So a body with a "<"
	 * is served as escaped text, the same way as a foreign one; HTML has no CDATA sections, so
	 * none is stepped over. The browser does not apply such a body as a script or a style.
	 *
	 * A body held out of the document (stashed) is put back first, so that it is judged and
	 * redacted like any other.
	 */
	private function redactRawTextBody(\DOMElement $element, bool $foreign, bool $asText, bool $readAsMarkup = false): void {
		foreach (iterator_to_array($element->childNodes) as $child) {
			if ($child->nodeType !== XML_TEXT_NODE && $child->nodeType !== XML_CDATA_SECTION_NODE) {
				continue;
			}
			$original = $this->inlineStashedBodies($child->nodeValue ?? '');
			$redacted = $original;
			$foreignMarkup = $foreign && self::holdsMarkup($original);
			if ($foreignMarkup || ($readAsMarkup && str_contains($original, '<'))) {
				if ($foreignMarkup) {
					// The browser builds elements from this markup that libxml does not have, a
					// breakout tag among them, so libxml's tree stops matching the browser's here too.
					$this->foreignContentBrokenOut = true;
				}
				$decoded = self::decodeCharacterReferences($this->redactText($original));
				$redacted = htmlspecialchars($this->redactText($decoded), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
			} elseif ($asText) {
				$redacted = $this->redactShownText($original);
			}
			if ($redacted !== ($child->nodeValue ?? '')) {
				$child->nodeValue = $redacted;
			}
		}
	}

	/**
	 * Whether a raw-text body opens a tag outside its CDATA sections. When the expression
	 * fails, the body counts as holding markup, so that it is redacted rather than let through.
	 */
	private static function holdsMarkup(string $body): bool {
		$outsideCdata = preg_replace('/<!\[CDATA\[.*?(?:\]\]>|$)/s', '', $body);
		return !is_string($outsideCdata) || preg_match('#</?[A-Za-z]#', $outsideCdata) !== 0;
	}

	/**
	 * Redact text that libxml keeps as raw text (a comment, a script / style body) but that
	 * the browser shows. The browser may decode character references in it, so the rules run
	 * over the decoded text as well; when they find something only there, the text is served
	 * escaped, which shows the same where references are decoded and opens nothing anywhere.
	 */
	private function redactShownText(string $text): string {
		$redacted = $this->redactText($text);
		$decoded = self::decodeCharacterReferences($redacted);
		if ($decoded !== $redacted) {
			$redactedDecoded = $this->redactText($decoded);
			if ($redactedDecoded !== $decoded) {
				return htmlspecialchars($redactedDecoded, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
			}
		}
		return $redacted;
	}

	/**
	 * Put the stashed bodies whose placeholders appear in $text back in, and note them so
	 * that they are not restored a second time after serialization.
	 */
	private function inlineStashedBodies(string $text): string {
		if ($this->stashMarker === null || !str_contains($text, $this->stashMarker)) {
			return $text;
		}
		return self::scanned(preg_replace_callback(
			'/' . $this->stashMarker . '(\d+)E/',
			function (array $m): string {
				$index = (int)$m[1];
				if (!isset($this->stashBodies[$index]) || isset($this->stashInlined[$index])) {
					return $m[0];
				}
				$this->stashInlined[$index] = true;
				return $this->stashBodies[$index];
			},
			$text
		));
	}

	/** Integration points of SVG and MathML: elements whose content is HTML again. */
	private const SVG_HTML_INTEGRATION_POINTS = ['foreignobject', 'desc', 'title'];
	private const MATHML_TEXT_INTEGRATION_POINTS = ['mi', 'mo', 'mn', 'ms', 'mtext'];

	/**
	 * Namespace ('html', 'svg' or 'math') the HTML parser gives $element when its parent is
	 * $parent in $parentNs (null and 'html' at the top). redactNode() works it out from the
	 * top down.
	 *
	 * A start tag takes the namespace of its parent, unless the parent is HTML or an
	 * integration point, where <svg> and <math> open their own namespace and every other tag
	 * is HTML. So an integration point counts only in its own namespace: <svg> written
	 * straight inside <math> is a MathML element and its <desc> is not one. A breakout tag
	 * such as <b> or <p> is HTML wherever it is written, so an <svg> below it is a new root.
	 */
	private static function foreignNamespaceOf(\DOMElement $element, ?\DOMElement $parent, string $parentNs): string {
		if (!self::followsHtmlRules($element, $parent, $parentNs)) {
			return self::isBreakoutTag($element) ? 'html' : $parentNs;
		}
		$name = strtolower($element->tagName);
		return $name === 'svg' || $name === 'math' ? $name : 'html';
	}

	/**
	 * Whether the browser reads the start tag of $element by the HTML rules: its parent is
	 * HTML or an integration point of its own namespace.
	 */
	private static function followsHtmlRules(\DOMElement $element, ?\DOMElement $parent, string $parentNs): bool {
		$name = strtolower($element->tagName);
		$parentName = $parent === null ? '' : strtolower($parent->tagName);
		return $parentNs === 'html'
			|| ($parentNs === 'svg' && in_array($parentName, self::SVG_HTML_INTEGRATION_POINTS, true))
			|| ($parentNs === 'math' && in_array($parentName, self::MATHML_TEXT_INTEGRATION_POINTS, true)
				&& $name !== 'mglyph' && $name !== 'malignmark')
			|| ($parentNs === 'math' && $parentName === 'annotation-xml'
				&& ($name === 'svg' || self::isHtmlAnnotationXml($parent)));
	}

	/**
	 * HTML start tags that end foreign content: the browser closes the svg / math elements
	 * they are written in and reads them, and everything below them, as HTML.
	 */
	private const FOREIGN_BREAKOUT_TAGS = [
		'b', 'big', 'blockquote', 'body', 'br', 'center', 'code', 'dd', 'div', 'dl', 'dt', 'em',
		'embed', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'head', 'hr', 'i', 'img', 'li', 'listing',
		'menu', 'meta', 'nobr', 'ol', 'p', 'pre', 'ruby', 's', 'small', 'span', 'strong', 'strike',
		'sub', 'sup', 'table', 'tt', 'u', 'ul', 'var',
	];

	/** Whether $element, written in foreign content, ends it (see FOREIGN_BREAKOUT_TAGS). */
	private static function isBreakoutTag(\DOMElement $element): bool {
		$name = strtolower($element->tagName);
		return in_array($name, self::FOREIGN_BREAKOUT_TAGS, true)
			|| ($name === 'font' && ($element->hasAttribute('color') || $element->hasAttribute('face') || $element->hasAttribute('size')));
	}

	/**
	 * Whether a MathML annotation-xml is an HTML integration point. The browser compares the
	 * encoding as written, ignoring only ASCII case, so " text/html" is not one.
	 */
	private static function isHtmlAnnotationXml(\DOMElement $element): bool {
		return in_array(strtolower($element->getAttribute('encoding')), ['text/html', 'application/xhtml+xml'], true);
	}

	/**
	 * Decode character references the way a browser does in markup, in one pass so that
	 * "&amp;#64;" stays "&#64;". Numeric references count without their ";" too; one that
	 * names no usable character becomes U+FFFD.
	 */
	private static function decodeCharacterReferences(string $text): string {
		if (!str_contains($text, '&')) {
			return $text;
		}
		return preg_replace_callback(
			'/&(?:#([xX])([0-9A-Fa-f]+);?|#([0-9]+);?|[A-Za-z][A-Za-z0-9]*;)/',
			static function (array $m): string {
				if (($m[2] ?? '') === '' && ($m[3] ?? '') === '') {
					return html_entity_decode($m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
				}
				$isHex = ($m[2] ?? '') !== '';
				$digits = ltrim($isHex ? $m[2] : $m[3], '0');
				$code = strlen($digits) > 8 ? -1 : (int)($isHex ? hexdec($digits === '' ? '0' : $digits) : $digits);
				if ($code <= 0 || $code > 0x10FFFF) {
					return "\u{FFFD}";
				}
				$char = html_entity_decode('&#' . $code . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8');
				return str_starts_with($char, '&#') ? "\u{FFFD}" : $char;
			},
			$text
		) ?? $text;
	}

	/**
	 * Apply textual redactions, leaving base64 `data:` URI payloads alone.
	 *
	 * Such a payload is encoded binary, not prose: the heuristics below cannot recognise
	 * a secret inside it, but they do match it by accident — a run of digits reads as a
	 * phone number and the payload as a whole reads as an opaque token — which replaces
	 * the image data and blanks out every inline image in the document. Data URIs that
	 * are not base64 stay in scope, since those carry readable text.
	 *
	 * @param bool $isAttribute the text is an attribute value. There a payload may be
	 *   wrapped over several lines, as `base64` and `openssl base64` print it: the browser
	 *   drops the line breaks from the URL. A following line counts only if it is base64
	 *   through to its end ("=" only as trailing padding), so "password=x" on the next line
	 *   is still redacted. In text, a line break ends the payload.
	 */
	private function redactText(string $text, bool $isAttribute = false): string {
		if (stripos($text, ';base64,') === false) {
			return $this->redactPatterns($text);
		}

		$wrapped = $isAttribute ? '(?:\r?\n[ \t]*[A-Za-z0-9+\/]++={0,2}(?![A-Za-z0-9+\/=%]))*' : '';
		$parts = preg_split(
			'/(data:[^\s"\'<>,)]*;base64,[A-Za-z0-9+\/=%]*' . $wrapped . ')/i',
			$text,
			-1,
			PREG_SPLIT_DELIM_CAPTURE
		);
		if ($parts === false) {
			return $this->redactPatterns($text);
		}

		$out = '';
		foreach ($parts as $i => $part) {
			// Odd indices are the captured data: URIs; everything else is ordinary text.
			$out .= ($i % 2 === 1) ? $part : $this->redactPatterns($part);
		}
		return $out;
	}

	/** Stands in for a whole text that a redaction rule could not scan. */
	private const UNSCANNABLE = '[REDACTED-UNSCANNABLE]';

	/**
	 * Apply textual redactions (order matters for overlapping patterns).
	 *
	 * A rule whose regex errors out (PCRE backtrack, recursion or JIT stack limit) would
	 * otherwise hand its input on unscanned, so the whole text is hidden instead.
	 */
	private function redactPatterns(string $text): string {
		try {
			return $this->applyRedactionRules($text);
		} catch (\UnexpectedValueException $e) {
			return self::UNSCANNABLE;
		}
	}

	/**
	 * Result of a preg_* call that has to succeed for the text to count as scanned.
	 *
	 * @throws \UnexpectedValueException when the regex engine gave up
	 */
	private static function scanned(?string $result): string {
		if ($result === null) {
			throw new \UnexpectedValueException(preg_last_error_msg());
		}
		return $result;
	}

	private function applyRedactionRules(string $text): string {
		// 0. Password in a URL's userinfo: the part after "user:" and before the "@" that
		// precedes the host. Runs before the email rule, which would otherwise read the
		// password and the host as one address and hide the host along with it.
		$text = self::scanned(preg_replace(
			'/(?<=:\/\/)([^\/\s:@<>"\']+):[^@\s\/<>"\']+@/',
			'$1:[REDACTED]@',
			$text
		));

		// 1. Email addresses
		$text = self::scanned(preg_replace(
			'/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/',
			'[REDACTED-EMAIL]',
			$text
		));

		// 2. Phone numbers (loose international / JP / US style).
		// The run of digits and separators is taken possessively, so the engine never
		// steps back through it: a long run of spaces, dashes or parentheses used to be
		// re-scanned from every position, which is quadratic in its length. Where the
		// number ends, and whether it touches a following word, is worked out in
		// redactPhoneRun() instead. See there for how a run is judged.
		$text = self::scanned(preg_replace_callback(
			'/(?<!\w)\+?[\d\s\-()]{7,}+(?=(\w?))/',
			static fn (array $m): string => self::redactPhoneRun($m[0], $m[1] !== ''),
			$text
		));

		// 3. Private / localhost URLs (before IPv4 so full private URLs keep PRIVATE-URL label)
		// Host labels internal/intranet/localhost require a host boundary (not mere prefixes).
		$text = self::scanned(preg_replace(
			'/\bhttps?:\/\/(?:(?:localhost|127\.0\.0\.1|::1)(?=[:\/\s<>"\']|$)|(?:10\.\d{1,3}\.\d{1,3}\.\d{1,3})|(?:192\.168\.\d{1,3}\.\d{1,3})|(?:172\.(?:1[6-9]|2\d|3[01])\.\d{1,3}\.\d{1,3})|(?:internal|intranet)(?=[:\/\s<>"\']|$))[^\s<>"\']*/i',
			'[REDACTED-PRIVATE-URL]',
			$text
		));

		// 4. IPv4 addresses (bare; URLs with private hosts already replaced above)
		$text = self::scanned(preg_replace(
			'/\b(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)\b/',
			'[REDACTED-IPV4]',
			$text
		));

		// 5. Common credential patterns (query string, attributes, bare key=value, JSON).
		// $1 keeps the key and $2 the separator as written, so only the value changes.
		// The key may end a longer name ("access_token", "DB_PASSWORD", "db.password"):
		// the keyword only has to start after a character that is not a letter or digit,
		// which "\b" did not allow after "_". It still has to end at the separator, so
		// "token_count" and "author" stay. The separator takes blanks around "=" or ":"
		// and a quote on either side ("password = x", "\"password\": \"x\"").
		// The value is restricted to ASCII and bounded in length: credentials are ASCII in
		// practice, and Japanese prose has no ASCII whitespace to stop at, so an unbounded
		// class swallowed the rest of the text node — "本節では auth: の考え方を説明します。"
		// collapsed to "本節では auth=[REDACTED]".
		$text = self::scanned(preg_replace(
			'/(?<![A-Za-z0-9])(password|passwd|pwd|token|api[_-]?key|secret|auth|bearer)(["\']?[ \t]*[=:][ \t]*["\']?)[^&\s<>"\'\x80-\xFF]{3,256}/i',
			'$1$2[REDACTED]',
			$text
		));

		// 6. Long opaque token-like strings (base64-ish, jwt-ish, etc) - heuristic.
		// Do not include '/' so URL paths are not swallowed as one token.
		//
		// Length alone is not enough. '_' and '-' are in the class, so kebab/snake_case
		// identifiers match as one token, and technical documents are full of them:
		// file names, slugs, branch names, constants. Those read as secrets and the
		// reader loses the very thing the document points at — including, for a document
		// long enough to name itself, its own file name.
		// So the length filter picks candidates and readsLikeIdentifier() lets the
		// readable ones through. See docs/local/bugfix_redaction-long-identifiers-*.md.
		$text = self::scanned(preg_replace_callback(
			'/\b[A-Za-z0-9+_=-]{24,}\b/',
			fn (array $m): string => $this->readsLikeIdentifier($m[0]) ? $m[0] : '[REDACTED-SECRET]',
			$text
		));

		// 7. Bearer tokens separated by a blank ("Authorization: Bearer x"), shorter than
		// the long-token rule above picks up. The value has to carry a digit or one of
		// _ ~ + / = so prose ("the bearer authentication") is left alone.
		$text = self::scanned(preg_replace(
			'/(?<![A-Za-z0-9])(bearer[ \t]+)(?=[A-Za-z0-9._~+\/=-]*[0-9_~+\/=])[A-Za-z0-9._~+\/=-]{8,}/i',
			'$1[REDACTED]',
			$text
		));

		return $text;
	}

	/**
	 * Redact the phone numbers in one run of digits and separators.
	 *
	 * What survives is decided by how many digits a candidate actually carries:
	 * E.164 caps a phone number at 15 digits and the shortest JP number has 10, so
	 * a shorter run is an identifier that merely looks long — an employee or order
	 * number, a year-month pair — and redacting it hides the very content the
	 * reader opened the document for. ISO dates are dropped before counting because
	 * spaces are part of the run, so a run can span a date and a phone number at
	 * once ("090-1234-5678 2026-07-17") and a date alone must never count as one.
	 * Trade-off: 8-9 digit national numbers (e.g. HK, NO) are no longer matched.
	 *
	 * A run can hold several numbers. A line break or two or more blank characters
	 * (a list, a table column) separate candidates. Within a candidate that carries
	 * more than 15 digits, each blank-separated token that is a whole number by itself
	 * ("03-1234-5678 090-1234-5678", "ID 12345 090-1234-5678") is judged on its own.
	 * Numbers split across a line break, or with two or more blanks inside them, are
	 * not recognised.
	 *
	 * @param bool $touchesWord the run is directly followed by a word character
	 */
	private static function redactPhoneRun(string $run, bool $touchesWord): string {
		$end = strlen($run);
		// Digits glued to a following word ("5678abc") belong to that word.
		if ($touchesWord) {
			while ($end > 0 && self::isDigit($run[$end - 1])) {
				$end--;
			}
		}
		// A number ends with a digit; trailing separators go back unchanged.
		while ($end > 0 && !self::isDigit($run[$end - 1])) {
			$end--;
		}
		$tail = substr($run, $end);
		$run = substr($run, 0, $end);
		if ($run === '') {
			return $tail;
		}

		$parts = preg_split('/(\s{2,}|\n)/', $run, -1, PREG_SPLIT_DELIM_CAPTURE);
		if ($parts === false) {
			throw new \UnexpectedValueException(preg_last_error_msg());
		}
		$out = '';
		foreach ($parts as $i => $part) {
			// Odd indices are the captured separators.
			$out .= ($i % 2 === 1) ? $part : self::redactPhoneCandidate($part, true);
		}
		return $out . $tail;
	}

	/**
	 * @param bool $splitWide try blank-separated tokens when the candidate is too long
	 */
	private static function redactPhoneCandidate(string $candidate, bool $splitWide): string {
		// The run allows spaces and parentheses, so a candidate can carry leading padding
		// ("... (2026-07-17") and trailing separators; both are kept outside the label.
		$leadLength = strspn($candidate, " \t\n\r\v\f(");
		$end = strlen($candidate);
		while ($end > $leadLength && !self::isDigit($candidate[$end - 1])) {
			$end--;
		}
		$lead = substr($candidate, 0, $leadLength);
		$core = substr($candidate, $leadLength, $end - $leadLength);
		$trail = substr($candidate, $end);

		$withoutDates = self::scanned(preg_replace('/\d{4}-\d{2}-\d{2}/', '', $core));
		$digitCount = strlen(self::scanned(preg_replace('/\D+/', '', $withoutDates)));
		if ($digitCount >= 10 && $digitCount <= 15) {
			return $lead . '[REDACTED-PHONE]' . $trail;
		}
		if ($digitCount <= 15 || !$splitWide) {
			return $candidate;
		}

		$tokens = preg_split('/(\s+)/', $candidate, -1, PREG_SPLIT_DELIM_CAPTURE);
		if ($tokens === false) {
			throw new \UnexpectedValueException(preg_last_error_msg());
		}
		$out = '';
		foreach ($tokens as $i => $token) {
			$out .= ($i % 2 === 1) ? $token : self::redactPhoneCandidate($token, false);
		}
		return $out;
	}

	private static function isDigit(string $char): bool {
		$code = ord($char);
		return $code >= 0x30 && $code <= 0x39;
	}

	/**
	 * Whether a token that passed the length filter reads as a human-written identifier
	 * rather than an opaque secret.
	 *
	 * Deliberately strict: a miss here leaks a secret, while a false exemption only
	 * costs one unredacted identifier. Every part has to look written, not generated.
	 *
	 *   reference_developer-identity      -> true  (three words joined by separators)
	 *   MAX_CONNECTION_POOL_SIZE          -> true  (upper-case constant)
	 *   overview_component-layout_2026-01 -> true  (words plus short numbers)
	 *   token_prefix_QwZx7YtRbNmKpLdVeJhGf -> false (one part is long and case-mixed)
	 *   QwErTy_UiOpAs_DfGhJk_LzXcVbNm     -> false (parts alternate case内部で)
	 *   eyJhbGciOiJIUzI1NiIsInR5cCI6Ikp   -> false (no separator at all)
	 */
	private function readsLikeIdentifier(string $token): bool {
		// '+' and '=' belong to base64, never to identifiers.
		if (str_contains($token, '+') || str_contains($token, '=')) {
			return false;
		}

		// A secret is one unbroken run. Identifiers of this length are built from parts.
		$parts = preg_split('/[_-]+/', $token, -1, PREG_SPLIT_NO_EMPTY);
		if ($parts === false || count($parts) < 2) {
			return false;
		}

		foreach ($parts as $part) {
			// Long parts defeat the point: 'token_prefix_<21 random chars>' is still a secret.
			if (strlen($part) > 15) {
				return false;
			}
			$isWord = preg_match('/^(?:[a-z]+|[A-Z]+|[A-Z][a-z]+|[a-z]+(?:[A-Z][a-z]+)+)$/', $part) === 1;
			$isShortNumber = preg_match('/^[0-9]{1,4}$/', $part) === 1;
			if (!$isWord && !$isShortNumber) {
				return false;
			}
		}

		// All-numeric runs (ids, card-like sequences) are not identifiers.
		foreach ($parts as $part) {
			if (preg_match('/^[A-Za-z]/', $part) === 1) {
				return true;
			}
		}
		return false;
	}
}
