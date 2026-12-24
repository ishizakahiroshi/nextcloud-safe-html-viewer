<?php

declare(strict_types=1);

namespace OCA\SafeHtmlViewer\Tests\Unit\Controller;

use OCA\SafeHtmlViewer\Controller\ViewController;
use OCA\SafeHtmlViewer\Service\PreviewChrome;
use OCA\SafeHtmlViewer\Service\RedactionService;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Share\IAttributes;
use OCP\Share\IShare;
use PHPUnit\Framework\TestCase;

/**
 * Servers from 31 on expose canSeeContent(); older ones only carry the attribute.
 */
interface ShareWithContentCheck extends IShare {
	public function canSeeContent(): bool;
}

class ViewControllerTest extends TestCase {

	private const BODY = '<html><body><p>Quarterly figures</p></body></html>';

	public function testRawServesAFileThatIsNotShared(): void {
		$file = $this->htmlFile($this->plainStorage());
		$response = $this->controller([$file])->raw(42);

		$this->assertSame(200, $response->getStatus());
		$this->assertInstanceOf(DataDisplayResponse::class, $response);
		$this->assertStringContainsString('Quarterly figures', $response->getData());
		$this->assertStringNotContainsString('allow-same-origin', $response->getHeaders()['Content-Security-Policy']);
	}

	public function testRawServesAShareThatAllowsDownload(): void {
		$file = $this->htmlFile($this->sharedStorage($this->shareWithDownload(true)));
		$response = $this->controller([$file])->raw(42);

		$this->assertSame(200, $response->getStatus());
		$this->assertStringContainsString('Quarterly figures', $response->getData());
	}

	public function testRawRefusesAShareWithDownloadDisabled(): void {
		$file = $this->htmlFile($this->sharedStorage($this->shareWithDownload(false)));
		$response = $this->controller([$file])->raw(42);

		$this->assertSame(403, $response->getStatus());
		$this->assertStringNotContainsString('Quarterly figures', $response->getData());
	}

	public function testPreviewRefusesAShareWithDownloadDisabled(): void {
		$file = $this->htmlFile($this->sharedStorage($this->shareWithDownload(false)));
		$response = $this->controller([$file])->preview(42);

		$this->assertSame(403, $response->getStatus());
	}

	public function testPreviewNoticeSaysThePageCanReachOtherServers(): void {
		$notice = 'Scripts in this preview are running. They cannot access your Nextcloud session. The previewed page can communicate with other servers.';
		$response = $this->controller([$this->htmlFile($this->plainStorage())])->preview(42);

		$this->assertSame(200, $response->getStatus());
		$this->assertStringContainsString('<p class="notice">' . $notice . '</p>', $response->getData());

		// The text is the translation key, so a changed text without its entry falls back to English.
		$ja = json_decode((string)file_get_contents(__DIR__ . '/../../../l10n/ja.json'), true);
		$this->assertTrue(isset($ja['translations'][$notice]), 'Japanese translation of the notice');
	}

	public function testRawRefusesWhenTheShareDeniesContent(): void {
		$share = $this->createMock(ShareWithContentCheck::class);
		$share->method('canSeeContent')->willReturn(false);
		$file = $this->htmlFile($this->sharedStorage($share));
		$response = $this->controller([$file])->raw(42);

		$this->assertSame(403, $response->getStatus());
	}

	public function testRawFollowsTheServerWhenItAllowsViewingWithoutDownload(): void {
		// canSeeContent() already folds in the admin setting; core's WebDAV GET serves
		// the content in this case, so the preview does too.
		$attributes = $this->createMock(IAttributes::class);
		$attributes->method('getAttribute')->willReturn(false);
		$share = $this->createMock(ShareWithContentCheck::class);
		$share->method('getAttributes')->willReturn($attributes);
		$share->method('canSeeContent')->willReturn(true);
		$file = $this->htmlFile($this->sharedStorage($share));
		$response = $this->controller([$file])->raw(42);

		$this->assertSame(200, $response->getStatus());
	}

	public function testRawRefusesWhenTheShareCannotBeRead(): void {
		$storage = $this->createMock(ISharedStorage::class);
		$storage->method('instanceOfStorage')->willReturn(true);
		$storage->method('getShare')->willThrowException(new \RuntimeException('share gone'));
		$file = $this->htmlFile($storage);
		$response = $this->controller([$file])->raw(42);

		$this->assertSame(403, $response->getStatus());
	}

	public function testRawUsesAnotherMountWhenTheFirstOneIsRestricted(): void {
		// The same file id can be reachable both through a restricted share and through
		// a path the user may download from; the open path decides.
		$restricted = $this->htmlFile($this->sharedStorage($this->shareWithDownload(false)));
		$open = $this->htmlFile($this->plainStorage());
		$response = $this->controller([$restricted, $open])->raw(42);

		$this->assertSame(200, $response->getStatus());
		$this->assertStringContainsString('Quarterly figures', $response->getData());
	}

	public function testRawIsSandboxedWithoutSameOrigin(): void {
		$response = $this->controller([$this->htmlFile($this->plainStorage())])->raw(42);

		$this->assertStringStartsWith(
			'sandbox allow-scripts allow-popups;',
			$response->getHeaders()['Content-Security-Policy']
		);
	}

	public function testRawRefusesContentLargerThanTheRecordedSize(): void {
		// getSize() is what the file cache recorded. On external storage the file can have
		// grown since, and the size limit has to hold for what was really read.
		$body = '<p>' . str_repeat('a', ViewController::MAX_PREVIEW_BYTES) . '</p>';
		$file = $this->htmlFile($this->plainStorage(), $body, 100);
		$response = $this->controller([$file])->raw(42);

		$this->assertSame(413, $response->getStatus());
		$this->assertStringContainsString('5 MB', $response->getData());
	}

	public function testRefusesAFileOverTheLimitAndNamesTheLimit(): void {
		$file = $this->htmlFile($this->plainStorage(), self::BODY, ViewController::MAX_PREVIEW_BYTES + 1);

		foreach (['raw', 'preview'] as $route) {
			$response = $this->controller([$file])->$route(42);
			$this->assertSame(413, $response->getStatus());
			$this->assertStringContainsString('5 MB', $response->getData());
		}
	}

	public function testPreviewNamesThePageAndTheFrame(): void {
		$response = $this->controller([$this->htmlFile($this->plainStorage())])->preview(42);

		$this->assertSame(200, $response->getStatus());
		$this->assertStringContainsString('<html lang="de-DE">', $response->getData());
		$this->assertStringContainsString('<title>Safe HTML preview</title>', $response->getData());
		$this->assertStringContainsString('title="Safe HTML preview"', $response->getData());
	}

	private function controller(array $nodes): ViewController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('reader');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getById')->willReturn($nodes);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($userFolder);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$l10n->method('getLanguageCode')->willReturn('de_DE');
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRoute')->willReturn('/apps/safe_html_viewer/raw/42');

		return new ViewController(
			'safe_html_viewer',
			$this->createMock(IRequest::class),
			$root,
			$session,
			new RedactionService(),
			$l10n,
			$urls,
			new PreviewChrome()
		);
	}

	private function htmlFile(IStorage $storage, string $body = self::BODY, ?int $size = null): File {
		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($storage);
		$file->method('isReadable')->willReturn(true);
		$file->method('getName')->willReturn('report.html');
		$file->method('getMimeType')->willReturn('text/html');
		$file->method('getSize')->willReturn($size ?? strlen($body));
		$file->method('getContent')->willReturn($body);
		return $file;
	}

	private function plainStorage(): IStorage {
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')->willReturn(false);
		return $storage;
	}

	private function sharedStorage(IShare $share): ISharedStorage {
		$storage = $this->createMock(ISharedStorage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(
			static fn (string $class): bool => $class === ISharedStorage::class
		);
		$storage->method('getShare')->willReturn($share);
		return $storage;
	}

	private function shareWithDownload(bool $download): IShare {
		$attributes = $this->createMock(IAttributes::class);
		$attributes->method('getAttribute')->willReturnCallback(
			static fn (string $scope, string $key): ?bool
				=> ($scope === 'permissions' && $key === 'download') ? $download : null
		);
		$share = $this->createMock(IShare::class);
		$share->method('getAttributes')->willReturn($attributes);
		return $share;
	}
}
