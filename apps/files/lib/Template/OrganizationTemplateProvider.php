<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Template;

use OCA\Files\ConfigLexicon;
use OCA\Files_Sharing\ViewOnly;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Template\ICustomTemplateProvider;
use OCP\Files\Template\Template;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\User\Exceptions\UserNotFoundException;

/** An administrator explicitly publishes this folder's contents to all users. */
class OrganizationTemplateProvider implements ICustomTemplateProvider {
	private ?Folder $folder = null;

	public function __construct(
		private IRootFolder $rootFolder,
		private IAppConfig $config,
		private IURLGenerator $urlGenerator,
		private IGroupManager $groupManager,
		private IEncryptionManager $encryptionManager,
	) {
	}

	/** With per-user encryption keys only the owner can decrypt the templates */
	public function isSupported(): bool {
		return !$this->encryptionManager->isEnabled()
			|| $this->encryptionManager->getDefaultEncryptionModuleId() !== 'OC_DEFAULT_MODULE'
			|| $this->config->getValueBool('encryption', 'useMasterKey', true);
	}

	/** @return array{owner: string, folder: int} */
	public function getSelection(): array {
		$selection = $this->config->getValueArray('files', ConfigLexicon::ORGANIZATION_TEMPLATE_FOLDER, []);
		return ['owner' => (string)($selection['owner'] ?? ''), 'folder' => (int)($selection['folder'] ?? 0)];
	}

	public function setSelection(string $owner, int $folder): void {
		$this->config->setValueArray('files', ConfigLexicon::ORGANIZATION_TEMPLATE_FOLDER, ['owner' => $owner, 'folder' => $folder]);
		$this->folder = null;
	}

	public function getFolder(): Folder {
		if ($this->folder !== null) {
			return $this->folder;
		}
		$selection = $this->getSelection();
		if ($selection['owner'] !== '' && $selection['folder'] > 0 && $this->isSupported() && $this->groupManager->isInGroup($selection['owner'], 'admin')) {
			foreach ($this->rootFolder->getUserFolder($selection['owner'])->getById($selection['folder']) as $folder) {
				if ($folder instanceof Folder && $folder->isReadable()) {
					return $this->folder = $folder;
				}
			}
		}
		throw new NotFoundException('No organization template folder available');
	}

	#[\Override]
	public function getCustomTemplates(string $mimetype): array {
		try {
			$folder = $this->getFolder();
			$templates = [];
			foreach ($folder->searchByMime($mimetype) as $file) {
				if ($this->isTemplate($file)) {
					$template = new Template(self::class, (string)$file->getId(), $file);
					$template->setHasPreview(true);
					$template->setCustomPreviewUrl($this->urlGenerator->linkToOCSRouteAbsolute('files.OrganizationTemplate.preview', ['id' => (string)$file->getId(), 'etag' => $file->getEtag()]));
					$templates[] = $template;
				}
			}
			return $templates;
		} catch (NotFoundException|NotPermittedException|UserNotFoundException $e) {
			return [];
		}
	}

	#[\Override]
	public function getCustomTemplate(string $template): File {
		if (!ctype_digit($template)) {
			throw new NotFoundException('Invalid template identifier');
		}
		$folder = $this->getFolder();
		foreach ($folder->getById((int)$template) as $file) {
			if ($this->isTemplate($file) && $folder->getRelativePath($file->getPath()) !== null) {
				return $file;
			}
		}
		throw new NotFoundException('Template no longer available');
	}

	/** @psalm-assert-if-true File $node */
	private function isTemplate(Node $node): bool {
		return $node instanceof File && $node->isReadable() && ViewOnly::canDownloadThroughMount($node);
	}
}
