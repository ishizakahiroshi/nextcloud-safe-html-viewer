<?php

declare(strict_types=1);

namespace OCA\SafeHtmlViewer\Tests\Unit\Service;

use OCA\SafeHtmlViewer\Service\RedactionService;
use PHPUnit\Framework\TestCase;

/**
 * A "<script" or "<style" that the browser reads as text, or as SVG / MathML markup, is
 * not where a raw-text body starts. Stashing from there handed the following markup back
 * unredacted. All content is made up.
 */
class RedactionTextElementStashTest extends TestCase {

	private RedactionService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->service = new RedactionService();
	}

	public function testRedactsAfterXmpShowingAScriptTag(): void {
		$html = '<p>Add this tag:</p><xmp><script src="app.js"></xmp>'
			. '<p>Contact alice@example.com / password=hunter2abc</p><script>init();</script>';
		$out = $this->service->redact($html);
		$this->assertStringNotContainsString('alice@example.com', $out);
		$this->assertStringNotContainsString('hunter2abc', $out);
		$this->assertStringContainsString('init();', $out);
	}

	/**
	 * @dataProvider textElements
	 */
	public function testRedactsAfterTextElementHoldingAnUnclosedScriptTag(string $tag): void {
		$html = '<html><body><' . $tag . '><script src="a.js"></' . $tag . '>'
			. '<p>alice@example.com</p><script>var t="</i>";</script></body></html>';
		$out = $this->service->redact($html);
		$this->assertStringContainsString('[REDACTED-EMAIL]', $out);
		$this->assertStringNotContainsString('alice@example.com', $out);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function textElements(): array {
		return [
			'noscript' => ['noscript'],
			'iframe' => ['iframe'],
			'noembed' => ['noembed'],
			'noframes' => ['noframes'],
		];
	}

	/**
	 * @dataProvider foreignElements
	 */
	public function testRedactsAfterStyleInsideForeignContent(string $tag): void {
		// Inside <svg> and <math> a <style> body is markup: the "</svg>" in it ends the
		// element and what follows is ordinary HTML again.
		$html = '<' . $tag . '><style>.a{}</' . $tag . '><p>alice@example.com</p><style>.b{}</style>';
		$out = $this->service->redact($html);
		$this->assertStringContainsString('[REDACTED-EMAIL]', $out);
		$this->assertStringNotContainsString('alice@example.com', $out);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function foreignElements(): array {
		return [
			'svg' => ['svg'],
			'math' => ['math'],
		];
	}

	/**
	 * @dataProvider foreignRawTextElements
	 */
	public function testRedactsMarkupInsideForeignStyleOrScript(string $foreign, string $tag): void {
		// The browser reads the "<p>" in there as an HTML element that leaves the <svg> /
		// <math> and is shown, while libxml keeps it as the text of the <style> / <script>.
		$html = '<p>a</p><' . $foreign . '><' . $tag . '><p>alice@example.com</p></' . $tag . '></' . $foreign . '>';
		$out = $this->service->redact($html);
		$this->assertStringContainsString('[REDACTED-EMAIL]', $out);
		$this->assertStringNotContainsString('alice@example.com', $out);
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function foreignRawTextElements(): array {
		return [
			'svg style' => ['svg', 'style'],
			'math style' => ['math', 'style'],
			'svg script' => ['svg', 'script'],
		];
	}

	/**
	 * @dataProvider foreignMarkupWithCharacterReferences
	 */
	public function testRedactsCharacterReferencesInForeignMarkup(string $html, string $secret, string $label): void {
		// In foreign content the browser decodes character references in that markup, so
		// "&#64;" is shown as "@" in the element that breaks out.
		$out = $this->service->redact($html);
		$this->assertStringNotContainsString($secret, $out);
		$this->assertStringContainsString($label, $out);
	}

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function foreignMarkupWithCharacterReferences(): array {
		return [
			'decimal' => ['<p>a</p><svg><style><p>alice&#64;example.com</p></style></svg>', 'alice&#64;example.com', '[REDACTED-EMAIL]'],
			'hex' => ['<svg><style><p>alice&#x40;example.com</p></style></svg>', 'alice&#x40;example.com', '[REDACTED-EMAIL]'],
			'upper hex' => ['<svg><style><p>alice&#X40;example.com</p></style></svg>', 'alice&#X40;example.com', '[REDACTED-EMAIL]'],
			'named' => ['<svg><style><p>alice&commat;example.com</p></style></svg>', 'alice&commat;example.com', '[REDACTED-EMAIL]'],
			'no semicolon' => ['<svg><style><p>alice&#64example.com</p></style></svg>', 'alice&#64example.com', '[REDACTED-EMAIL]'],
			'math style' => ['<math><style><p>alice&#64;example.com</p></style></math>', 'alice&#64;example.com', '[REDACTED-EMAIL]'],
			'svg script' => ['<svg><script><p>alice@example&#46;com</p></script></svg>', 'alice@example&#46;com', '[REDACTED-EMAIL]'],
			'phone' => ['<svg><style><p>090&#45;1234&#45;5678</p></style></svg>', '090&#45;1234&#45;5678', '[REDACTED-PHONE]'],
			'credential' => ['<svg><style><p>password&#61;hunter2abc</p></style></svg>', 'hunter2abc', '[REDACTED]'],
			'attribute' => ['<svg><style><img alt="alice&#64;example.com"></style></svg>', 'alice&#64;example.com', '[REDACTED-EMAIL]'],
		];
	}

	public function testKeepsForeignScriptInCdataAsWritten(): void {
		// A CDATA section is text in foreign content: the "<" in it opens nothing.
		$script = '<![CDATA[ var t = "aB3xY9qZ7wL2mN5pR8sT1uV4kJ6hG0fD"; if (a<b) f(); ]]>';
		$out = $this->service->redact('<svg><script>' . $script . '</script></svg>');
		$this->assertStringContainsString($script, $out);
	}

	/**
	 * @dataProvider htmlIntegrationPoints
	 */
	public function testKeepsHtmlStyleInsideAnIntegrationPointAsWritten(string $open, string $close): void {
		// There <style> is an HTML element again: its body is raw text the browser does not
		// show, like any other style body.
		$css = '.x{content:"<b>"} /* 090-1234-5678 */';
		$out = $this->service->redact($open . '<style>' . $css . '</style>' . $close);
		$this->assertStringContainsString($css, $out);
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function htmlIntegrationPoints(): array {
		return [
			'foreignObject' => ['<svg><foreignObject>', '</foreignObject></svg>'],
			'desc' => ['<svg><desc>', '</desc></svg>'],
			'mtext' => ['<math><mtext>', '</mtext></math>'],
			'annotation-xml' => ['<math><annotation-xml encoding="text/html">', '</annotation-xml></math>'],
			'annotation-xml with upper-case encoding' => ['<math><annotation-xml encoding="Application/XHTML+XML">', '</annotation-xml></math>'],
			// <svg> right below annotation-xml or a text integration point is SVG again.
			'desc of svg in annotation-xml' => ['<math><annotation-xml><svg><desc>', '</desc></svg></annotation-xml></math>'],
			'desc of svg in mi' => ['<math><mi><svg><desc>', '</desc></svg></mi></math>'],
		];
	}

	/**
	 * @dataProvider foreignElementsNamedLikeIntegrationPoints
	 */
	public function testRedactsInsideElementsThatOnlyLookLikeIntegrationPoints(string $open, string $close): void {
		// "mtext" means nothing in SVG, and annotation-xml without an HTML encoding stays
		// MathML, so a <style> in them is still foreign and its "<p>" is shown.
		$out = $this->service->redact($open . '<style><p>alice@example.com</p></style>' . $close);
		$this->assertStringContainsString('[REDACTED-EMAIL]', $out);
		$this->assertStringNotContainsString('alice@example.com', $out);
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function foreignElementsNamedLikeIntegrationPoints(): array {
		return [
			'mtext in svg' => ['<svg><mtext>', '</mtext></svg>'],
			'foreignObject in math' => ['<math><foreignObject>', '</foreignObject></math>'],
			'annotation-xml without encoding' => ['<math><annotation-xml>', '</annotation-xml></math>'],
			// Written straight inside <math>, <svg> is a MathML element, and <math> inside
			// <svg> an SVG one, so their children are not integration points either.
			'desc of svg in math' => ['<math><svg><desc>', '</desc></svg></math>'],
			'mi of math in svg' => ['<svg><math><mi>', '</mi></math></svg>'],
			'annotation-xml of math in svg' => ['<svg><math><annotation-xml encoding="text/html">', '</annotation-xml></math></svg>'],
			// The encoding is compared as written, ignoring only case.
			'annotation-xml encoding with leading space' => ['<math><annotation-xml encoding=" text/html">', '</annotation-xml></math>'],
			'annotation-xml encoding with trailing newline' => ["<math><annotation-xml encoding=\"text/html\n\">", '</annotation-xml></math>'],
		];
	}

	public function testRedactsScriptInsideDescOfSvgInMath(): void {
		$out = $this->service->redact('<math><svg><desc><script><p>alice@example.com</p></script></desc></svg></math>');
		$this->assertStringContainsString('[REDACTED-EMAIL]', $out);
		$this->assertStringNotContainsString('alice@example.com', $out);
	}

	/**
	 * @dataProvider integrationPointsBehindABreakoutTag
	 */
	public function testRedactsInsideIntegrationPointsBehindABreakoutTag(string $html): void {
		// An HTML tag such as <b> or <p> ends the svg / math it is written in, so the <svg> or
		// <math> after it opens a new root: its mi / desc / annotation-xml is not an
		// integration point, and the <p> in the style is shown.
		$out = $this->service->redact($html);
		$this->assertStringContainsString('[REDACTED-EMAIL]', $out);
		$this->assertStringNotContainsString('alice@example.com', $out);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function integrationPointsBehindABreakoutTag(): array {
		$style = '<style><p>alice@example.com</p></style>';
		return [
			'svg mi under b in math' => ['<math><b><svg><mi>' . $style . '</mi></svg></b></math>'],
			'math desc under span in svg' => ['<svg><span><math><desc><script><p>alice@example.com</p></script></desc></math></span></svg>'],
			'svg annotation-xml under p in math' => ['<math><p><svg><annotation-xml encoding="text/html">' . $style . '</annotation-xml></svg></p></math>'],
			'math title under div in svg' => ['<svg><div><math><title>' . $style . '</title></math></div></svg>'],
			'svg mi under font with size in math' => ['<math><font size="1"><svg><mi>' . $style . '</mi></svg></font></math>'],
		];
	}

	/**
	 * @dataProvider integrationPointsAfterABreakoutTag
	 */
	public function testRedactsInsideIntegrationPointsAfterABreakoutTag(string $html): void {
		// The breakout tag closes the foreign elements it is written in, which libxml keeps
		// open, so the end tags after it close outer elements in the browser: there the style
		// lands in svg / math, not in the integration point it is in for libxml.
		$out = $this->service->redact($html);
		$this->assertStringContainsString('[REDACTED-EMAIL]', $out);
		$this->assertStringNotContainsString('alice@example.com', $out);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function integrationPointsAfterABreakoutTag(): array {
		$style = '<style><p>alice@example.com</p></style>';
		return [
			'desc' => ['<svg><g><desc><math><g><p></p></g></math>' . $style . '</desc></g></svg>'],
			'annotation-xml' => ['<math><g><annotation-xml encoding="text/html"><svg><g><b></b></g></svg>' . $style . '</annotation-xml></g></math>'],
			'mi' => ['<math><g><mi><svg><g><br></g></svg>' . $style . '</mi></g></math>'],
			'foreignObject' => ['<svg><g><foreignObject><math><g><p></p></g></math>' . $style . '</foreignObject></g></svg>'],
			'sibling font with size' => ['<math><font size="1"></font><svg><mi>' . $style . '</mi></svg></math>'],
			// The "<p>" in a foreign script body is a breakout tag for the browser as well.
			'breakout tag inside a foreign script' => ['<svg><g><script><p>a</p></script><math><desc>' . $style . '</desc></math></g></svg>'],
		];
	}

	public function testKeepsForeignScriptWithoutMarkupAsWritten(): void {
		// Without a "<" nothing in the body can become a shown element, so it is left alone
		// like any other script body.
		$html = '<svg><script>var phone = "090 1234 5678";</script><style>.a{fill:#123456}</style></svg>';
		$out = $this->service->redact($html);
		$this->assertStringContainsString('var phone = "090 1234 5678";', $out);
		$this->assertStringContainsString('.a{fill:#123456}', $out);
	}

	public function testStillStashesScriptsAfterInlineSvg(): void {
		$html = '<html><body><svg viewBox="0 0 1 1"><svg><circle r="1"/></svg></svg><svg/>'
			. '<script>var t="</i>";</script><style>.a{content:"</td>"}</style></body></html>';
		$out = $this->service->redact($html);
		$this->assertStringContainsString('var t="</i>";', $out);
		$this->assertStringContainsString('content:"</td>"', $out);
	}

	public function testCdataInsideSvgIsSteppedOverWhole(): void {
		// Read as a bogus comment, the CDATA would end at its first ">" and the "<svg>" in it
		// would count as a nested element that never closes, so nothing after it was stashed.
		$html = '<svg><![CDATA[ a > <svg> ]]></svg><script>var t="</i>";</script>';
		$out = $this->service->redact($html);
		$this->assertStringContainsString('var t="</i>";', $out);
	}
}
