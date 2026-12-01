<?php

declare(strict_types=1);

namespace OCA\SafeHtmlViewer\Tests\Unit\Service;

use OCA\SafeHtmlViewer\Service\RedactionService;
use PHPUnit\Framework\TestCase;

/**
 * The phone number rule on long runs and on several numbers in one run, and what any
 * rule does when the regex engine gives up.
 */
class RedactionPhoneRuleTest extends TestCase {

	private RedactionService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->service = new RedactionService();
	}

	/**
	 * @dataProvider longSeparatorRuns
	 */
	public function testStaysLinearOnLongSeparatorRuns(string $run): void {
		// Every position of a long run of separators used to be tried as a phone number
		// and scanned to the end, which is quadratic in the length of the run.
		$html = '<pre>x' . $run . 'y</pre>';
		$start = microtime(true);
		$out = $this->service->redact($html);
		$elapsed = microtime(true) - $start;
		$this->assertStringContainsString('x', $out);
		$this->assertStringContainsString('y', $out);
		$this->assertStringNotContainsString('[REDACTED-PHONE]', $out);
		$this->assertLessThan(1.0, $elapsed);
	}

	public static function longSeparatorRuns(): array {
		return [
			'spaces and newlines' => [str_repeat(" \n", 100000)],
			'dashes, spaces and parentheses' => [str_repeat('- ()', 50000)],
		];
	}

	public function testRedactsEachNumberOnItsOwnLine(): void {
		$html = "<pre>090-1111-2222\n090-3333-4444\n</pre>";
		$out = $this->service->redact($html);
		$this->assertStringNotContainsString('090-1111-2222', $out);
		$this->assertStringNotContainsString('090-3333-4444', $out);
		$this->assertSame(2, substr_count($out, '[REDACTED-PHONE]'));
	}

	public function testRedactsNumbersSeparatedByASingleSpace(): void {
		$html = '<p>TEL 03-1234-5678 090-1234-5678</p>';
		$out = $this->service->redact($html);
		$this->assertStringNotContainsString('03-1234-5678', $out);
		$this->assertStringNotContainsString('090-1234-5678', $out);
	}

	public function testRedactsNumberNextToAShortNumber(): void {
		$html = '<p>ID 12345 090-1234-5678</p><p>〒100-0001 03-1234-5678</p>';
		$out = $this->service->redact($html);
		$this->assertStringNotContainsString('090-1234-5678', $out);
		$this->assertStringNotContainsString('03-1234-5678', $out);
		$this->assertStringContainsString('12345', $out);
		$this->assertStringContainsString('100-0001', $out);
	}

	public function testRedactsNumberFollowedBySpaceAndWord(): void {
		$html = '<p>090-1234-5678 abc</p>';
		$out = $this->service->redact($html);
		$this->assertStringNotContainsString('090-1234-5678', $out);
		$this->assertStringContainsString('[REDACTED-PHONE] abc', $out);
	}

	public function testLeavesDigitsGluedToAWordAlone(): void {
		$html = '<p>ref 090-1234-5678abc</p>';
		$out = $this->service->redact($html);
		$this->assertStringContainsString('090-1234-5678abc', $out);
	}

	public function testFailsClosedWhenTheRegexEngineGivesUp(): void {
		// A rule that errors out must not let its text node through unredacted.
		$limit = ini_get('pcre.backtrack_limit');
		$jit = ini_get('pcre.jit');
		ini_set('pcre.jit', '0');
		ini_set('pcre.backtrack_limit', '1');
		try {
			$out = $this->service->redact(
				'<p>Contact alice@example.com or password=hunter2abc today, '
				. str_repeat('notes ', 40) . '</p>'
			);
		} finally {
			ini_set('pcre.backtrack_limit', (string)$limit);
			ini_set('pcre.jit', (string)$jit);
		}
		$this->assertStringNotContainsString('alice@example.com', $out);
		$this->assertStringNotContainsString('hunter2abc', $out);
	}
}
