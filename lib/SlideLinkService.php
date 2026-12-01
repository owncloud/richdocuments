<?php
/**
 * @copyright Copyright (c) 2026, ownCloud GmbH
 * @license AGPL-3.0
 *
 * This code is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License, version 3,
 * as published by the Free Software Foundation.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License, version 3,
 * along with this program.  If not, see <http://www.gnu.org/licenses/>
 *
 */

namespace OCA\Richdocuments;

use OCA\Richdocuments\Db\Wopi;
use OCP\AppFramework\Http;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use OCP\ILogger;
use OCP\IURLGenerator;

/**
 * Resolves the persistent links Collabora Online stores for the source
 * presentations of the slide import ("slide library") feature.
 *
 * A persistent link is "<fileId>_<instanceId>". It is resolved for one user
 * at a time: the answer carries a read-only WOPI token issued for that user
 * and that file only.
 */
class SlideLinkService {
	/** The persistent link that asks for the sources the storage adds on its own */
	public const DEFAULTS = 'DEFAULTS';

	/** The most persistent links answered in one request */
	public const MAX_LINKS = 64;

	/** The most library files offered to a user */
	public const MAX_DEFAULTS = 50;

	public const MAX_PERSISTENT_LINK_LENGTH = 1024;

	public const PRESENTATION_MIMETYPES = [
		'application/vnd.oasis.opendocument.presentation',
		'application/vnd.oasis.opendocument.presentation-template',
		'application/vnd.oasis.opendocument.presentation-flat-xml',
		'application/vnd.openxmlformats-officedocument.presentationml.presentation',
		'application/vnd.openxmlformats-officedocument.presentationml.slideshow',
		'application/vnd.openxmlformats-officedocument.presentationml.template',
		'application/vnd.ms-powerpoint',
		'application/vnd.ms-powerpoint.presentation.macroEnabled.12',
	];

	/**
	 * @var IConfig
	 */
	private $config;

	/**
	 * @var AppConfig
	 */
	private $appConfig;

	/**
	 * @var DocumentService
	 */
	private $documentService;

	/**
	 * @var FileService
	 */
	private $fileService;

	/**
	 * @var IRootFolder
	 */
	private $rootFolder;

	/**
	 * @var IURLGenerator
	 */
	private $urlGenerator;

	/**
	 * @var ILogger
	 */
	private $logger;

	public function __construct(
		IConfig $config,
		AppConfig $appConfig,
		DocumentService $documentService,
		FileService $fileService,
		IRootFolder $rootFolder,
		IURLGenerator $urlGenerator,
		ILogger $logger
	) {
		$this->config = $config;
		$this->appConfig = $appConfig;
		$this->documentService = $documentService;
		$this->fileService = $fileService;
		$this->rootFolder = $rootFolder;
		$this->urlGenerator = $urlGenerator;
		$this->logger = $logger;
	}

	/**
	 * Whether slide import is offered at all
	 */
	public function isEnabled(): bool {
		return $this->appConfig->slideImportEnabled();
	}

	/**
	 * Whether slides can be imported into a document of this mimetype
	 */
	public function isPresentation(string $mimetype): bool {
		return \in_array($mimetype, self::PRESENTATION_MIMETYPES, true);
	}

	/**
	 * Whether the string can be used as a persistent link: not unusually
	 * long and without control characters
	 */
	public static function isValidPersistentLink($persistentLink): bool {
		return \is_string($persistentLink)
			&& $persistentLink !== ''
			&& \strlen($persistentLink) <= self::MAX_PERSISTENT_LINK_LENGTH
			&& \preg_match('/[\x00-\x1f\x7f]/', $persistentLink) !== 1;
	}

	/**
	 * The persistent link of a file of this instance
	 */
	public function getPersistentLink(int $fileId): string {
		return $fileId . '_' . $this->config->getSystemValue('instanceid');
	}

	/**
	 * Resolve one persistent link for the user.
	 *
	 * The answer always names the persistent link. On success it carries the
	 * WOPISrc, a read-only AccessToken, BaseFileName and LastModifiedTime;
	 * otherwise a Status (404 unknown file, 403 no access).
	 *
	 * @param string $userId the user the open document is edited by
	 * @param string $persistentLink the link to resolve
	 * @param string $serverHost origin stored with the issued token
	 * @param int|null $openFileId the open document, which is no source of itself
	 */
	public function resolve(string $userId, string $persistentLink, string $serverHost, ?int $openFileId = null): array {
		$fileId = $this->parsePersistentLink($persistentLink);
		if ($fileId === null) {
			return ['PersistentLink' => $persistentLink, 'Status' => Http::STATUS_NOT_FOUND];
		}

		return $this->createLink($userId, $fileId, $persistentLink, $serverHost, $openFileId);
	}

	/**
	 * Build the link entry of a file for the user, under the given persistent link.
	 *
	 * @param string $userId the user the token is issued for
	 * @param int $fileId the source presentation
	 * @param string $persistentLink the link the entry answers for
	 * @param string $serverHost origin stored with the issued token
	 * @param int|null $openFileId the open document, which is no source of itself
	 */
	public function createLink(string $userId, int $fileId, string $persistentLink, string $serverHost, ?int $openFileId = null): array {
		if ($openFileId !== null && $fileId === $openFileId) {
			return ['PersistentLink' => $persistentLink, 'Status' => Http::STATUS_NOT_FOUND];
		}

		$this->fileService->setupUserFS($userId);

		$file = $this->getUserFile($userId, $fileId);
		if ($file === null) {
			return ['PersistentLink' => $persistentLink, 'Status' => Http::STATUS_NOT_FOUND];
		}

		$docInfo = $this->documentService->getDocumentByUserId($userId, $fileId, null);
		if ($docInfo === null || !$this->canImportFrom($docInfo)) {
			return ['PersistentLink' => $persistentLink, 'Status' => Http::STATUS_FORBIDDEN];
		}

		try {
			$tokenArray = $this->generateToken($fileId, $serverHost, $docInfo['owner'], $userId);
		} catch (\Exception $e) {
			$this->logger->error('Slide link: cannot issue token - {error}', ['app' => 'richdocuments', 'error' => $e->getMessage()]);
			return ['PersistentLink' => $persistentLink, 'Status' => Http::STATUS_INTERNAL_SERVER_ERROR];
		}

		return [
			'PersistentLink' => $persistentLink,
			'WOPISrc' => $this->getWopiSrc($fileId),
			'AccessToken' => $tokenArray['access_token'],
			'BaseFileName' => $file->getName(),
			'LastModifiedTime' => Helper::toISO8601($file->getMTime()),
		];
	}

	/**
	 * The library sources offered to the user without being asked for: the
	 * presentations in the configured slide library folder of the user.
	 * Sharing that folder with a group offers the library to the group.
	 *
	 * @param string $userId the user the open document is edited by
	 * @param string $serverHost origin stored with the issued tokens
	 * @param int|null $openFileId the open document, which is no source of itself
	 * @param string[] $skip persistent links that are answered already
	 * @return array[] link entries, successful ones only
	 */
	public function getDefaults(string $userId, string $serverHost, ?int $openFileId = null, array $skip = []): array {
		$libraryPath = \trim($this->appConfig->getAppValue('slide_library_folder'), '/');
		if ($libraryPath === '') {
			return [];
		}

		$this->fileService->setupUserFS($userId);

		try {
			$library = $this->rootFolder->getUserFolder($userId)->get($libraryPath);
		} catch (NotFoundException $e) {
			return [];
		}
		if (!($library instanceof Folder)) {
			return [];
		}

		$fileIds = [];
		foreach (self::PRESENTATION_MIMETYPES as $mimetype) {
			foreach ($library->searchByMime($mimetype) as $node) {
				if ($node instanceof File) {
					$fileIds[$node->getId()] = true;
				}
			}
		}

		$links = [];
		foreach (\array_keys($fileIds) as $fileId) {
			if (\count($links) >= self::MAX_DEFAULTS) {
				break;
			}
			$persistentLink = $this->getPersistentLink($fileId);
			if (\in_array($persistentLink, $skip, true)) {
				continue;
			}
			$link = $this->createLink($userId, $fileId, $persistentLink, $serverHost, $openFileId);
			if (!isset($link['Status'])) {
				$links[] = $link;
			}
		}
		return $links;
	}

	/**
	 * The file id a persistent link of this instance names, or null
	 */
	private function parsePersistentLink(string $persistentLink): ?int {
		if (!self::isValidPersistentLink($persistentLink)) {
			return null;
		}

		$parts = \explode('_', $persistentLink);
		if (\count($parts) !== 2 || !\ctype_digit($parts[0])) {
			return null;
		}
		if ($parts[1] !== $this->config->getSystemValue('instanceid')) {
			return null;
		}
		return (int)$parts[0];
	}

	/**
	 * Slides are copied out of the source, so the user needs the same rights
	 * as for downloading it: no secure view, no federated share, and it has
	 * to be a presentation.
	 */
	private function canImportFrom(array $docInfo): bool {
		return $docInfo['allowExport'] === true
			&& $docInfo['secureView'] !== true
			&& $docInfo['federatedServer'] === null
			&& $this->isPresentation($docInfo['mimetype']);
	}

	private function getUserFile(string $userId, int $fileId): ?File {
		$nodes = $this->rootFolder->getUserFolder($userId)->getById($fileId);
		foreach ($nodes as $node) {
			if ($node instanceof File && $node->isReadable()) {
				return $node;
			}
		}
		return null;
	}

	/**
	 * The WOPISrc of the unversioned file in the shared session, the same
	 * one the editor is opened with, so a source that is open is found live.
	 */
	private function getWopiSrc(int $fileId): string {
		$documentId = $this->getPersistentLink($fileId) . '_0_0';
		return $this->urlGenerator->linkToRouteAbsolute('richdocuments.Wopi.wopiCheckFileInfo', ['documentId' => $documentId]);
	}

	/**
	 * Issue a token that only reads the source. Collabora Online refuses to
	 * take slides out of a document that cannot be exported, and only
	 * sources the user may export get this far.
	 *
	 * @throws \Exception
	 */
	protected function generateToken(int $fileId, string $serverHost, string $ownerUid, string $editorUid): array {
		$row = new Wopi();
		return $row->generateToken($fileId, 0, Wopi::ATTR_CAN_VIEW | Wopi::ATTR_CAN_EXPORT, $serverHost, $ownerUid, $editorUid);
	}
}
