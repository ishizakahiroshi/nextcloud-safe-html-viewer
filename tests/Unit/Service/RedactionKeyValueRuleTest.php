<?php

declare(strict_types=1);

namespace OCA\SafeHtmlViewer\Tests\Unit\Service;

use OCA\SafeHtmlViewer\Service\RedactionService;
use PHPUnit\Framework\TestCase;

/**
 * Credential-shaped text written the way configuration files, logs and API docs write
 * it. All values are made up.
 */
class RedactionKeyValueRuleTest extends TestCase {

	private RedactionService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->service = new RedactionService();
	}

	/**
	 * @dataProvider credentialForms
	 */
	public function testRedactsCredentialForms(string $text, string $secret, string $expected): void {
		$out = $this->service->redact('<pre>' . $text . '</pre>');
		$this->assertStringNotContainsString($secret, $out);
		$this->assertStringContainsString($expected, $out);
	}

	/** @return array<string, array{string, string, string}> */
	public static function credentialForms(): array {
		return [
			'key name ending in token' => [
				'https://api.example.com/cb?access_token=abc123def&amp;x=1',
				'abc123def',
				'access_token=[REDACTED]',
			],
			'upper case env name' => ['DB_PASSWORD=hunter2', 'hunter2', 'DB_PASSWORD=[REDACTED]'],
			'dotted key name' => ['db.password=hunter2', 'hunter2', 'db.password=[REDACTED]'],
			'blanks around equals' => ['password = hunter2abc', 'hunter2abc', 'password = [REDACTED]'],
			'quoted value' => ['password: "hunter2abc"', 'hunter2abc', 'password: "[REDACTED]"'],
			'json member' => ['{"password": "hunter2abc"}', 'hunter2abc', '{"password": "[REDACTED]"}'],
			'single quoted value' => ["secret='s3cr3tval'", 's3cr3tval', 'secret=\'[REDACTED]\''],
			'bearer header' => ['Authorization: Bearer abc123.def456', 'abc123.def456', 'Bearer [REDACTED]'],
			'url userinfo' => [
				'git clone https://deploy:hunter2abc@git.example.com/repo.git',
				'hunter2abc',
				'https://deploy:[REDACTED]@git.example.com/repo.git',
			],
		];
	}

	public function testKeepsWordsThatOnlyContainAKeyword(): void {
		$html = '<p>author: Alice Example, token_count=12345, The bearer of this letter</p>';
		$out = $this->service->redact($html);
		$this->assertStringContainsString('author: Alice Example', $out);
		$this->assertStringContainsString('token_count=12345', $out);
		$this->assertStringContainsString('The bearer of this letter', $out);
		$this->assertStringNotContainsString('[REDACTED]', $out);
	}

	public function testKeepsJapaneseProseAfterAKeyword(): void {
		$html = '<p>本節では auth = の考え方と "password": の書き方を説明します。</p>';
		$out = $this->service->redact($html);
		$this->assertStringContainsString('の考え方と', $out);
		$this->assertStringContainsString('の書き方を説明します。', $out);
		$this->assertStringNotContainsString('[REDACTED]', $out);
	}
}
