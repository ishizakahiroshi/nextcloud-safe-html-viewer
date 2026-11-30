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
