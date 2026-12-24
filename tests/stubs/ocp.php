<?php

declare(strict_types=1);

// Minimal stand-ins for the Nextcloud public API (OCP) that the controller touches, so
// its unit tests run without a Nextcloud checkout. tests/bootstrap.php loads this file
// only when the real OCP classes are not available. Only the members the app calls are
// declared; the signatures follow OCP closely enough for PHPUnit to mock them.

namespace OCP {
	interface IRequest {
	}

	interface IL10N {
		public function t(string $text, $parameters = []): string;

		public function getLanguageCode(): string;
	}

	interface IURLGenerator {
		public function linkToRoute(string $routeName, array $arguments = []): string;
	}

	interface IUser {
		public function getUID(): string;
	}

	interface IUserSession {
		public function getUser(): ?IUser;
	}
}

namespace OCP\AppFramework {
	use OCP\IRequest;

	abstract class Controller {
		protected string $appName;
		protected IRequest $request;

		public function __construct(string $appName, IRequest $request) {
			$this->appName = $appName;
			$this->request = $request;
		}
	}
}

namespace OCP\AppFramework\Http {
	class Response {
		private int $status;
		private array $headers;

		public function __construct(int $status = 200, array $headers = []) {
			$this->status = $status;
			$this->headers = $headers;
		}

		public function addHeader(string $name, string $value): static {
			$this->headers[$name] = $value;
			return $this;
		}

		public function getHeaders(): array {
			return $this->headers;
		}

		public function getStatus(): int {
			return $this->status;
		}
	}

	class DataDisplayResponse extends Response {
		private string $data;

		public function __construct(string $data = '', int $statusCode = 200, array $headers = []) {
			parent::__construct($statusCode, $headers);
			$this->data = $data;
		}

		public function getData(): string {
			return $this->data;
		}
	}
}

namespace OCP\Files\Storage {
	interface IStorage {
		public function instanceOfStorage(string $class): bool;
	}

	interface ISharedStorage extends IStorage {
		public function getShare(): \OCP\Share\IShare;
	}
}

namespace OCP\Share {
	interface IAttributes {
		public function getAttribute(string $scope, string $key): mixed;
	}

	// canSeeContent() is left out on purpose: older servers do not have it, and the
	// controller has to work either way. Tests add it through their own interface.
	interface IShare {
		public function getAttributes(): ?IAttributes;
	}
}

namespace OCP\Files {
	class NotFoundException extends \Exception {
	}

	class NotPermittedException extends \Exception {
	}

	interface Node {
		public function getStorage(): \OCP\Files\Storage\IStorage;

		public function isReadable(): bool;

		public function getName(): string;

		public function getMimeType(): string;

		public function getSize(): int|float;
	}

	interface File extends Node {
		public function getContent(): string;
	}

	interface Folder extends Node {
		/** @return Node[] */
		public function getById(int $id): array;
	}

	interface IRootFolder extends Folder {
		public function getUserFolder(string $userId): Folder;
	}
}
