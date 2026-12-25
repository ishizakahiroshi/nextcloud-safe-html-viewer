<?php

declare(strict_types=1);

namespace OCA\SafeHtmlViewer\Controller;

use OCA\SafeHtmlViewer\Service\PreviewChrome;
use OCA\SafeHtmlViewer\Service\RedactionService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\Response;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\ISharedStorage;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

class ViewController extends Controller {

	/** Max preview size in bytes (MVP). Larger files are rejected to avoid memory/CPU DoS. */
	public const MAX_PREVIEW_BYTES = 5 * 1024 * 1024;

	private IRootFolder $rootFolder;
	private IUserSession $userSession;
	private RedactionService $redactionService;
	private IL10N $l10n;
	private IURLGenerator $urlGenerator;
	private PreviewChrome $previewChrome;

	public function __construct(
		string $appName,
		IRequest $request,
		IRootFolder $rootFolder,
		IUserSession $userSession,
		RedactionService $redactionService,
		IL10N $l10n,
		IURLGenerator $urlGenerator,
		PreviewChrome $previewChrome
	) {
		parent::__construct($appName, $request);
		$this->rootFolder = $rootFolder;
		$this->userSession = $userSession;
		$this->redactionService = $redactionService;
		$this->l10n = $l10n;
		$this->urlGenerator = $urlGenerator;
		$this->previewChrome = $previewChrome;
	}

	/**
	 * Serve the HTML file content with sandbox CSP and redaction applied.
	 *
	 * - ACL is enforced by fetching the file through the current user's folder view.
	 * - Original file on storage is never modified.
	 * - CSP deliberately omits allow-same-origin.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function raw(int $fileId): Response {
		$file = $this->resolvePreviewableFile($fileId);
		if ($file instanceof Response) {
			return $file;
		}

		try {
			$content = $file->getContent();
		} catch (NotFoundException | NotPermittedException $e) {
			return $this->errorResponse('File not found or access denied', 404);
		} catch (\Throwable $e) {
			return $this->errorResponse('Unable to read file', 500);
		}
		// getSize() is the recorded size; on external storage the file may have grown since.
		if (strlen($content) > self::MAX_PREVIEW_BYTES) {
			return $this->tooLargeResponse();
		}

		$redacted = $this->redactionService->redact($content);

		$response = new DataDisplayResponse($redacted, 200, [
			'Content-Type'        => 'text/html; charset=utf-8',
			'Content-Disposition' => 'inline',
		]);

		// Critical security header: sandbox without allow-same-origin.
		// frame-ancestors/base-uri harden beyond sandbox alone (XFO remains as defense in depth).
		$response->addHeader(
			'Content-Security-Policy',
			"sandbox allow-scripts allow-popups; frame-ancestors 'self'; base-uri 'none'"
		);

		// Extra hardening headers
		$response->addHeader('X-Content-Type-Options', 'nosniff');
		$response->addHeader('Referrer-Policy', 'no-referrer');
		$response->addHeader('X-Frame-Options', 'SAMEORIGIN');

		return $response;
	}

	/**
	 * Parent page around the sandboxed raw document. The file body is not included.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function preview(int $fileId): Response {
		$file = $this->resolvePreviewableFile($fileId);
		if ($file instanceof Response) {
			return $file;
		}

		// Success only proves the file is previewable. Do not read it into this page.
		$iframeSrc = $this->urlGenerator->linkToRoute('safe_html_viewer.view.raw', ['fileId' => $fileId]);
		$notice = $this->l10n->t('Scripts in this preview are running. They cannot access your Nextcloud session. The previewed page can communicate with other servers.');
		$html = $this->previewChrome->html(
			$iframeSrc,
			$notice,
			$this->l10n->t('Safe HTML preview'),
			str_replace('_', '-', $this->l10n->getLanguageCode())
		);

		$response = new DataDisplayResponse($html, 200, [
			'Content-Type' => 'text/html; charset=utf-8',
		]);

		// No sandbox token on the parent. frame-ancestors 'none' — no X-Frame-Options.
		$response->addHeader(
			'Content-Security-Policy',
			"default-src 'none'; frame-src 'self'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'"
		);
		$response->addHeader('X-Content-Type-Options', 'nosniff');
		$response->addHeader('Referrer-Policy', 'no-referrer');

		return $response;
	}

	/**
	 * Login, ACL, share download restriction, HTML type, and size gate shared by raw()
	 * and preview().
	 */
	private function resolvePreviewableFile(int $fileId): File|Response {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->errorResponse('Unauthorized', 401);
		}

		try {
			$userFolder = $this->rootFolder->getUserFolder($user->getUID());
			$nodes = $userFolder->getById($fileId);
		} catch (NotFoundException | NotPermittedException $e) {
			return $this->errorResponse('File not found or access denied', 404);
		} catch (\Throwable $e) {
			return $this->errorResponse('Unable to access file', 500);
		}

		if (count($nodes) === 0) {
			return $this->errorResponse('File not found or access denied', 404);
		}

		// The same file id can be reachable through several mounts (own storage, a share,
		// a share of a parent folder). Use the first one that may hand out the content.
		$node = null;
		$restrictedByShare = false;
		foreach ($nodes as $candidate) {
			if (!$candidate instanceof File || !$candidate->isReadable()) {
				continue;
			}
			if (!$this->shareAllowsContent($candidate)) {
				$restrictedByShare = true;
				continue;
			}
			$node = $candidate;
			break;
		}
		if ($node === null) {
			return $this->errorResponse(
				$restrictedByShare ? 'Download is disabled for this share' : 'Not a readable file',
				403
			);
		}

		// Only HTML (and .htm) — matches the Files file action and product scope
		$name = strtolower($node->getName());
		$mime = $node->getMimeType();
		$isHtml = str_ends_with($name, '.html')
			|| str_ends_with($name, '.htm')
			|| $mime === 'text/html'
			|| $mime === 'application/xhtml+xml';

		if (!$isHtml) {
			return $this->errorResponse('Only HTML files can be previewed', 415);
		}

		$size = $node->getSize();
		if ($size < 0) {
			return $this->errorResponse('File size is unknown, so the file cannot be previewed', 413);
		}
		if ($size > self::MAX_PREVIEW_BYTES) {
			return $this->tooLargeResponse();
		}

		return $node;
	}

	/**
	 * Whether a node reached through a share may hand out its content.
	 *
	 * A share can be created with "allow download" turned off. isReadable() does not
	 * look at that, so without this check the raw route would return the body that
	 * WebDAV refuses. The condition follows core's WebDAV ViewOnlyPlugin: the share's
	 * canSeeContent() where the server has it (it also honours the admin setting that
	 * allows viewing without download), otherwise the download attribute itself.
	 * Wrapped storages are covered by instanceOfStorage(), and the share of a parent
	 * folder applies to the files inside it. Anything that cannot be decided is denied.
	 */
	private function shareAllowsContent(File $node): bool {
		try {
			$storage = $node->getStorage();
			if (!$storage->instanceOfStorage(ISharedStorage::class)) {
				return true;
			}
			/** @var ISharedStorage $storage */
			$share = $storage->getShare();
			if (method_exists($share, 'canSeeContent')) {
				return $share->canSeeContent() === true;
			}
			$attributes = $share->getAttributes();
			if ($attributes === null) {
				return true;
			}
			return $attributes->getAttribute('permissions', 'download') !== false;
		} catch (\Throwable $e) {
			return false;
		}
	}

	private function tooLargeResponse(): Response {
		$limit = intdiv(self::MAX_PREVIEW_BYTES, 1024 * 1024);
		return $this->errorResponse("File too large for preview (the limit is $limit MB)", 413);
	}

	private function errorResponse(string $message, int $status): Response {
		$resp = new DataDisplayResponse($message, $status, [
			'Content-Type' => 'text/plain; charset=utf-8',
		]);
		return $resp;
	}
}
