<?php

declare(strict_types=1);

namespace OCA\SafeHtmlViewer\Tests\Unit\Service;

use OCA\SafeHtmlViewer\Service\RedactionService;
use PHPUnit\Framework\TestCase;

/**
 * label="" is shown as text in a select box. All content is made up.
 */
class RedactionLabelAttributeTest extends TestCase {

	private RedactionService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->service = new RedactionService();
	}

	public function testRedactsLabelShownInASelectBox(): void {
		// The browser shows label="" as the text of an option or a group.
		$html = '<html><body><select><optgroup label="Desk 090-1234-5678">'
			. '<option label="alice@example.com" value="1">one</option>'
			. '<option label="営業部 192.0.2.10">two</option>'
			. '<option label="Plain name">three</option></optgroup></select></body></html>';
		$out = $this->service->redact($html);
		$this->assertStringContainsString('<optgroup label="Desk [REDACTED-PHONE]">', $out);
		$this->assertStringContainsString('<option label="[REDACTED-EMAIL]" value="1">one</option>', $out);
		$this->assertStringContainsString('<option label="営業部 [REDACTED-IPV4]">two</option>', $out);
		$this->assertStringContainsString('<option label="Plain name">three</option>', $out);
	}
}
