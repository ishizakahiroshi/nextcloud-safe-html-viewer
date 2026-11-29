<?php

declare(strict_types=1);

namespace OCA\SafeHtmlViewer\Tests\Unit\Service;

use OCA\SafeHtmlViewer\Service\RedactionService;
use PHPUnit\Framework\TestCase;

/**
 * Base64 data: URIs written over several lines. All content is made up.
 */
class RedactionDataUriTest extends TestCase {

	private RedactionService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->service = new RedactionService();
	}

	public function testDoesNotRedactLineWrappedBase64DataUriPayload(): void {
		// `base64`, `openssl base64` and Python's encodebytes wrap at 64-76 columns, and the
		// browser drops the line breaks from the URL. Only the first line used to be exempt.
		$lines = str_split(base64_encode(str_repeat("\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x01\x02\x03", 12)), 76);
		$html = '<p>図</p><img src="data:image/png;base64,' . implode("\n", $lines) . '">'
			. '<img src="data:image/png;base64,' . "\r\n    " . implode("\r\n    ", $lines) . '">';
		$out = $this->service->redact($html);
		$this->assertStringNotContainsString('[REDACTED-SECRET]', $out);
		foreach ($lines as $line) {
			$this->assertStringContainsString($line, $out);
		}
	}

	public function testWrappedDataUriExemptionStopsAtNonBase64Lines(): void {
		// A following line is part of the payload only if it is base64 through to its end.
		$html = '<a href="data:text/plain;base64,QUJDRA==' . "\n" . 'password=hunter2abc">x</a>'
			. '<pre>data:image/png;base64,QUJDRA==' . "\n" . 'Zm9vYmFyYmF6cXV4Zm9vYmFyYmF6cXV4</pre>';
		$out = $this->service->redact($html);
		$this->assertStringNotContainsString('hunter2abc', $out);
		// In text the exemption stays on one line: the token on the next line is redacted.
		$this->assertStringNotContainsString('Zm9vYmFyYmF6cXV4Zm9vYmFyYmF6cXV4', $out);
	}
}
