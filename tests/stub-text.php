<?php

namespace OCA\Text\Context {
	class SessionInfo {
		public ?string $content = null;

		public function __construct(
			public bool $readOnly,
			public bool $canAttachFiles,
			public ?\OCP\Files\Lock\ILock $lock,
		) {
		}
	}

	interface IContext {
		public function getId(): int;
		public function getType(): string;
		public function toString(): string;
		public function buildDocument(): \OCA\Text\Db\Document;
		public function prepareSession(): SessionInfo;
		public function isReadOnly(): bool;
		public function updateDocument(\OCA\Text\Db\Document $document): void;
		public function getFile(): ?\OCP\Files\File;
		public function loadContent(): ?string;
		public function save(string $content, callable $afterSave): void;
		public function cleanup(): void;
	}
}

namespace OCA\Text\Db {
	class Document {
		private array $values = [];

		public function __call(string $name, array $args): mixed {
			if (str_starts_with($name, 'set')) {
				$this->values[strtolower(substr($name, 3))] = $args[0] ?? null;
				return null;
			}
			if (str_starts_with($name, 'get')) {
				return $this->values[strtolower(substr($name, 3))] ?? null;
			}
			return null;
		}
	}
}
