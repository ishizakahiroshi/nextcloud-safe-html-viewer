<?php

declare(strict_types=1);

namespace OCA\SafeHtmlViewer\Tests\Unit\Service;

use OCA\SafeHtmlViewer\Service\RedactionService;
use PHPUnit\Framework\TestCase;

/**
 * Documents whose shape or encoding the parser does not take in one go: they must come
 * out whole, not cut off where libxml stopped. All content is made up.
 */
class RedactionDocumentInputTest extends TestCase {

	private RedactionService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->service = new RedactionService();
	}

	public function testKeepsBodyOfHtml5DocumentWithoutHtmlTag(): void {
		// <html>, <head> and <body> are optional in HTML5. libxml stopped at the top-level
		// <meta> and the preview had nothing after it.
		$html = '<!DOCTYPE html><meta charset="utf-8"><title>T</title>'
			. '<h1>Report</h1><p>body text</p><p>alice@example.com</p>';
		$out = $this->service->redact($html);
		$this->assertStringContainsString('Report', $out);
		$this->assertStringContainsString('body text', $out);
		$this->assertStringContainsString('[REDACTED-EMAIL]', $out);
		$this->assertStringNotContainsString('alice@example.com', $out);
	}

	public function testKeepsFragmentContentAfterTopLevelVoidElement(): void {
		$html = '<h1>T</h1><p>one</p><hr><p>two</p><p>password=hunter2abc</p>'
			. '<script>var t="</i>", m="bob@example.com";</script>';
		$out = $this->service->redact($html);
		$this->assertStringContainsString('two', $out);
		$this->assertStringContainsString('password=[REDACTED]', $out);
		$this->assertStringNotContainsString('hunter2abc', $out);
		// Parsed as a document, not handed to the text fallback: the script stays intact.
		$this->assertStringContainsString('var t="</i>", m="bob@example.com";', $out);
	}

	public function testDocumentsWithoutAFatalParseErrorKeepTheirShape(): void {
		// Only a parse that stopped early or lost blanks is redone; everything else is served as before,
		// without <html>/<body> added around a fragment.
		$out = $this->service->redact('<p>one</p><div>two</div>');
		$this->assertSame('<p>one</p><div>two</div>', trim($out));
	}

	/** @return array<string, array{string, string}> */
	public static function fragmentsWithBlanks(): array {
		return [
			'inline elements' => ['<b>a</b> <b>b</b>', '<b>a</b> <b>b</b>'],
			'links on lines of their own' => ["<a href=\"#1\">A</a>\n<a href=\"#2\">B</a>\n", "<a href=\"#1\">A</a>\n<a href=\"#2\">B</a>"],
			'after a doctype and a title' => ["<!DOCTYPE html>\n<title>T</title>\n<b>a</b> <b>b</b>", '<b>a</b> <b>b</b>'],
			'around a comment' => ['<b>a</b> <!-- c --><b>b</b>', '<b>a</b> <!-- c --><b>b</b>'],
			'around a script' => ['<b>a</b> <script>var t="</i>";</script> <b>b</b>', '<b>a</b> <script>var t="</i>";</script> <b>b</b>'],
			'non-ASCII text' => ["<b>営業</b>\r\n<i>部</i>", '<b>営業</b>'],
		];
	}

	/** @dataProvider fragmentsWithBlanks */
	#[\PHPUnit\Framework\Attributes\DataProvider('fragmentsWithBlanks')]
	public function testKeepsBlanksBetweenTopLevelElements(string $html, string $expected): void {
		// libxml has no parent to put a blank in at the top level and dropped it, so words
		// and links written next to each other ran together.
		$out = $this->service->redact($html);
		$this->assertStringContainsString($expected, $out);
		$this->assertDoesNotMatchRegularExpression('#</(?:b|a)><(?:b|a|i)\b#', $out);
	}

	public function testFragmentsKeptForTheirBlanksAreStillRedacted(): void {
		$html = '<b>alice@example.com</b> <a href="https://example.com/?from=192.0.2.10" title="bob@example.com">x</a> '
			. '<textarea><script>carol@example.com</script></textarea> '
			. '<svg><style><p>dave@example.com</p></style></svg> '
			. '<select><option label="erin@example.com">x</option></select> '
			. '<i>090-1234-5678</i> <plaintext> <script>frank@example.com</script>';
		$out = $this->service->redact($html);
		$this->assertStringContainsString('<b>[REDACTED-EMAIL]</b> <a ', $out);
		$this->assertStringContainsString('<i>[REDACTED-PHONE]</i> <plaintext>', $out);
		$this->assertStringNotContainsString('@example.com', $out);
		$this->assertStringNotContainsString('192.0.2.10', $out);
	}

	public function testBlanksDoNotChangeADocumentThatHasItsOwnBodyOrFrameset(): void {
		// Parsing these again would drop the attributes of a <body> that comes late, or put
		// a <body> in front of a <frameset>, which then no longer shows its frames.
		$out = $this->service->redact('<b>a</b> <b>b</b> <body class="dark"> <p>c</p></body>');
		$this->assertStringContainsString('<body class="dark">', $out);

		$out = $this->service->redact('<b></b> <i></i> <frameset cols="*,*"><frame src="a.html"></frameset>');
		$this->assertStringContainsString('<frameset cols="*,*">', $out);
		$this->assertStringNotContainsString('<body', $out);
	}

	public function testBlanksDoNotChangeADocumentTheSecondParseReadsDifferently(): void {
		// With a <body> added, libxml opens it inside the <noframes> and everything after
		// lands in there, where the browser shows it as text.
		$out = $this->service->redact('<noframes><i>n</i></noframes> <b>a</b> <script>var m = "bob@example.com";</script>');
		$this->assertStringContainsString('<i>n</i></noframes><b>a</b>', $out);

		// It also drops a <head> written further down, which ends the <math> in the browser:
		// the script body after it is then shown.
		$html = '<i>a</i> <math><head title="t"><script>alice@example.com<p></p></script></head></math>';
		$out = $this->service->redact($html);
		$this->assertStringContainsString('<head title="t">', $out);
		$this->assertStringNotContainsString('alice@example.com', $out);
	}

	public function testBlanksDoNotJoinTextsThatAreRedactedApart(): void {
		// With a <body> added, libxml joins the text on both sides of a stray </p>. The rules
		// do not take digits glued to a word for a phone number or an address.
		$out = $this->service->redact('<b>a</b> <i>b</i> ID</p>090-1234-5678');
		$this->assertStringContainsString('[REDACTED-PHONE]', $out);
		$this->assertStringNotContainsString('090-1234-5678', $out);

		$out = $this->service->redact("<h1>T</h1>\n<p class=\"x\"><div>Desk</div>host</p>192.0.2.10\n<b>a</b>");
		$this->assertStringContainsString('[REDACTED-IPV4]', $out);
		$this->assertStringNotContainsString('192.0.2.10', $out);
	}

	public function testKeepsDocumentAfterDeepNesting(): void {
		// libxml stops at 256 levels unless told otherwise, and everything after was lost.
		$html = '<html><body>' . str_repeat('<span>', 300) . 'DEEPMARK' . str_repeat('</span>', 300)
			. '<p>AFTERMARK</p><p>alice@example.com</p></body></html>';
		$out = $this->service->redact($html);
		$this->assertStringContainsString('DEEPMARK', $out);
		$this->assertStringContainsString('AFTERMARK', $out);
		$this->assertStringContainsString('[REDACTED-EMAIL]', $out);
		$this->assertStringNotContainsString('alice@example.com', $out);
	}

	public function testExtremeNestingStillComesBackRedacted(): void {
		// Past what the DOM walk is allowed to recurse through, the document goes to the
		// text fallback instead of failing or coming back cut off.
		$html = '<html><body>' . str_repeat('<span>', 50000) . 'DEEPMARK' . str_repeat('</span>', 50000)
			. '<p>AFTERMARK</p><p>alice@example.com</p></body></html>';
		$start = microtime(true);
		$out = $this->service->redact($html);
		$this->assertLessThan(10.0, microtime(true) - $start);
		$this->assertStringContainsString('AFTERMARK', $out);
		$this->assertStringContainsString('[REDACTED-EMAIL]', $out);
		$this->assertStringNotContainsString('alice@example.com', $out);
	}

	public function testDeepNestingFollowedByStrayEndTagsStaysFast(): void {
		// Without a depth limit libxml looks through every open element for each end tag
		// that closes none of them, so this took 10 s at this size and grew with its square.
		$html = str_repeat('<b>', 80000) . str_repeat('</i>', 80000) . '<p>alice@example.com</p>';
		$start = microtime(true);
		$out = $this->service->redact($html);
		$this->assertLessThan(1.0, microtime(true) - $start);
		$this->assertStringContainsString('[REDACTED-EMAIL]', $out);
		$this->assertStringNotContainsString('alice@example.com', $out);
	}

	public function testDeepNestingFollowedByRepeatedBodyStartTagsStaysFast(): void {
		// libxml also looks through every open element for each <body> start tag (to find a
		// <body> already open), so this took 9 s at this size and grew with its square.
		$html = str_repeat('<b>', 80000) . str_repeat('<body>', 80000) . '<p>alice@example.com</p>';
		$start = microtime(true);
		$out = $this->service->redact($html);
		$this->assertLessThan(1.0, microtime(true) - $start);
		$this->assertStringContainsString('[REDACTED-EMAIL]', $out);
		$this->assertStringNotContainsString('alice@example.com', $out);
	}

	public function testNestingPastTheDepthLimitIsFoundBeforeTheUnlimitedParse(): void {
		// A document turned away for its depth after the parse without a depth limit has
		// already been given that whole parse, so the nesting is estimated from the tags first.
		$exceeds = new \ReflectionMethod(RedactionService::class, 'nestingExceeds');
		if (PHP_VERSION_ID < 80100) {
			$exceeds->setAccessible(true);
		}
		$limit = 4096;

		// Start tags that are never closed, also behind a higher-priority element that keeps
		// the end tags from closing anything.
		$this->assertTrue($exceeds->invoke($this->service, str_repeat('<b>', 5000), $limit));
		$this->assertTrue($exceeds->invoke($this->service, str_repeat('<b><div></b>', 3000), $limit));
		// "/" inside an unquoted attribute value does not close the element.
		$this->assertTrue($exceeds->invoke($this->service, str_repeat('<b x=a/>', 5000), $limit));
		// Also when the "/" is the whole value, with or without blanks after the "=".
		$this->assertTrue($exceeds->invoke($this->service, str_repeat('<b x=/>', 5000), $limit));
		$this->assertTrue($exceeds->invoke($this->service, str_repeat('<b x= />', 5000), $limit));
		$this->assertTrue($exceeds->invoke($this->service, str_repeat("<b x=\n/>", 5000), $limit));
		// A quoted value ends at its quote, so "/>" after it still closes the element.
		$this->assertFalse($exceeds->invoke($this->service, str_repeat('<b x="a"/>', 5000), $limit));
		$this->assertFalse($exceeds->invoke($this->service, str_repeat('<b x=a />', 5000), $limit));

		// What libxml closes on its own does not count: matched end tags, void and
		// self-closed elements, start tags that close the current element, a repeated <body>,
		// and markup inside <script>.
		$this->assertFalse($exceeds->invoke($this->service, str_repeat('<div>', 300) . str_repeat('</div>', 300) . str_repeat('<span>x</span>', 5000), $limit));
		$this->assertFalse($exceeds->invoke($this->service, str_repeat('<img src="a.png"><br><path d="M0"/>', 5000), $limit));
		$this->assertFalse($exceeds->invoke($this->service, str_repeat('<p><b>text', 5000), $limit));
		$this->assertFalse($exceeds->invoke($this->service, '<ul>' . str_repeat('<li>item', 5000) . '</ul>', $limit));
		$this->assertFalse($exceeds->invoke($this->service, '<html><body>' . str_repeat('<body>', 5000) . '</body></html>', $limit));
		$this->assertFalse($exceeds->invoke($this->service, '<script>' . str_repeat('<b>', 5000) . '</script>', $limit));
	}

	public function testDeepRunOfUnclosedStartTagsComesBackRedacted(): void {
		// Turned away by the estimate before the unlimited parse, and still served redacted
		// through the text fallback.
		// The depth check after the parse sends these to the text fallback as well, so the
		// output alone cannot tell whether the parse without a depth limit was skipped.
		foreach (['<b>', '<b x=/>', '<b x= />'] as $tag) {
			$service = new RedactionService();
			$out = $service->redact(str_repeat($tag, 200000) . '<p>alice@example.com</p>');
			$this->assertStringContainsString('[REDACTED-EMAIL]', $out, $tag);
			$this->assertStringNotContainsString('alice@example.com', $out, $tag);
			$this->assertSame(0, $this->unlimitedParses($service), $tag);
		}
	}

	public function testDeepDocumentWithinTheBudgetIsStillParsed(): void {
		// Kept as a document (the stashed script comes back as written), not handed to the
		// text fallback, which would redact inside the script.
		$html = '<html><body>' . str_repeat('<div>', 300) . 'DEEPMARK' . str_repeat('</div>', 300)
			. '<script>var k = "aB3xY9qZ7wL2mN5pR8sT1uV4kJ6hG0fD";</script>'
			. '<p>alice@example.com</p></body></html>';
		$out = $this->service->redact($html);
		$this->assertStringContainsString('DEEPMARK', $out);
		$this->assertStringContainsString('var k = "aB3xY9qZ7wL2mN5pR8sT1uV4kJ6hG0fD";', $out);
		$this->assertStringContainsString('[REDACTED-EMAIL]', $out);
		// It got there through the parse without a depth limit.
		$this->assertGreaterThan(0, $this->unlimitedParses($this->service));
	}

	/** How many times $service has parsed a document without libxml's depth limit. */
	private function unlimitedParses(RedactionService $service): int {
		$count = new \ReflectionProperty(RedactionService::class, 'unlimitedParses');
		if (PHP_VERSION_ID < 80100) {
			$count->setAccessible(true);
		}
		return $count->getValue($service);
	}

	/**
	 * @dataProvider utf16Documents
	 */
	public function testReadsUtf16WithByteOrderMark(string $bom, string $encoding): void {
		// Windows PowerShell 5.1 writes UTF-16LE with a BOM by default; the preview used to
		// be the BOM bytes and one "<".
		$source = '<html><body><p>レポート本文</p><p>alice@example.com</p></body></html>';
		$out = $this->service->redact($bom . mb_convert_encoding($source, $encoding, 'UTF-8'));
		$this->assertStringContainsString('レポート本文', $out);
		$this->assertStringContainsString('[REDACTED-EMAIL]', $out);
		$this->assertStringNotContainsString('alice@example.com', $out);
		$this->assertTrue(mb_check_encoding($out, 'UTF-8'));
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function utf16Documents(): array {
		return [
			'little endian' => ["\xFF\xFE", 'UTF-16LE'],
			'big endian' => ["\xFE\xFF", 'UTF-16BE'],
		];
	}

	public function testKeepsTheDocumentAfterANulByte(): void {
		// libxml ends the document at a NUL byte without reporting an error, and the preview
		// silently lacked everything after it. The browser skips NUL bytes in text.
		$out = $this->service->redact(
			"<html><body><p>first</p>\0<p>second</p><p>ali\0ce@example.com</p><script>var t=\"</b>\";</script></body></html>"
		);
		$this->assertStringContainsString('<p>first</p><p>second</p>', $out);
		$this->assertStringContainsString('<p>[REDACTED-EMAIL]</p>', $out);
		$this->assertStringContainsString('var t="</b>";', $out);
		$this->assertStringNotContainsString("\0", $out);
	}

	/**
	 * @dataProvider legacyEncodedDocuments
	 */
	public function testServesLegacyEncodedDocumentAsUtf8Throughout(string $meta, string $encoding): void {
		// The markup was decoded by libxml, but stashed <script>/<style> bodies went back in
		// the original bytes, so one response mixed two encodings under charset=utf-8.
		$source = '<html><head>' . $meta
			. '<style>td{font-family:"ＭＳ Ｐゴシック"}</style>'
			. '<script>var s="表示";document.title=s;</script>'
			. '</head><body><p>本文</p><p>alice@example.com</p></body></html>';
		$out = $this->service->redact(mb_convert_encoding($source, $encoding, 'UTF-8'));
		$this->assertTrue(mb_check_encoding($out, 'UTF-8'));
		$this->assertStringContainsString('font-family:"ＭＳ Ｐゴシック"', $out);
		$this->assertStringContainsString('var s="表示";', $out);
		$this->assertStringContainsString('<p>本文</p>', $out);
		$this->assertStringContainsString('[REDACTED-EMAIL]', $out);
		// The declaration now matches what is served, so nothing decodes it a second time.
		$this->assertMatchesRegularExpression('/charset="?utf-8/i', $out);
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function legacyEncodedDocuments(): array {
		return [
			'shift_jis, http-equiv' => ['<meta http-equiv="Content-Type" content="text/html; charset=shift_jis">', 'CP932'],
			'euc-jp, charset attribute' => ['<meta charset="EUC-JP">', 'eucJP-win'],
		];
	}

	public function testKeepsUtf8BytesUnderAWrongLegacyDeclaration(): void {
		// Valid UTF-8 with high bytes is not what a Shift_JIS or Latin-1 file looks like;
		// reading it as the declared encoding would garble text that is fine as it is.
		$html = '<html><head><meta charset="iso-8859-1"><script>var s="表示";</script></head>'
			. '<body><p>本文</p></body></html>';
		$out = $this->service->redact($html);
		$this->assertStringContainsString('var s="表示";', $out);
		$this->assertStringContainsString('<p>本文</p>', $out);
	}

	public function testLeavesUndeclaredDocumentsAlone(): void {
		$html = '<html><body><p>本文</p></body></html>';
		$this->assertStringContainsString('<p>本文</p>', $this->service->redact($html));
	}
}
