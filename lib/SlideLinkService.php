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
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\ILogger;
use OCP\IURLGenerator;

/**
 * Resolves the persistent links Collabora Online stores for the source
 * presentations of the slide import ("slide library") feature.
 *
 * A persistent link is "<fileId>_<instanceId>". It is resolved for one user
 * at a time: the answer carries a read-only WOPI token issued for that user
 * and that file only. The filesystem of that user has to be set up.
 */
class SlideLinkService {
	/** The persistent link that asks for the sources the storage adds on its own */
	public const DEFAULTS = 'DEFAULTS';

	/** The most persistent links answered in one request */
	public const MAX_LINKS = 64;

	/** The most library files offered to a user */
	public const MAX_DEFAULTS = 50;

	public const MAX_PERSISTENT_LINK_LENGTH = 1024;

	/** The same list as presentationMimeFilter of Collabora Online */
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
		IRootFolder $rootFolder,
		IURLGenerator $urlGenerator,
		ILogger $logger
	) {
		$this->config = $config;
		$this->appConfig = $appConfig;
		$this->documentService = $documentService;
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
	 * Answer a linkaccess request: one entry per persistent link asked for,
	 * followed by the slide library when DEFAULTS is among them.
	 *
	 * The filesystem of the user has to be set up by the caller.
	 *
	 * @param string $userId the user the open document is edited by
	 * @param array $asked the persistent links of the request, unvalidated
	 * @param string $serverHost origin stored with the issued tokens
	 * @param int $openFileId the open document, which cannot be its own source
	 * @return array[] link entries
	 */
	public function resolveAll(string $userId, array $asked, string $serverHost, int $openFileId): array {
		$asked = \array_unique(\array_filter($asked, [self::class, 'isValidPersistentLink']));

		// DEFAULTS is the last link Collabora Online names, so it is taken
		// out before the others are limited
		$named = \array_slice(\array_values(\array_diff($asked, [self::DEFAULTS])), 0, self::MAX_LINKS);

		$links = [];
		foreach ($named as $persistentLink) {
			$links[] = $this->resolve($userId, $persistentLink, $serverHost, $openFileId);
		}
		if (\in_array(self::DEFAULTS, $asked, true)) {
			$links = \array_merge($links, $this->getDefaults($userId, $serverHost, $openFileId, $named));
		}
		return $links;
	}

	/**
	 * Resolve one persistent link for the user.
	 *
	 * The entry always names the persistent link. On success it is the link
	 * of the file, otherwise it carries a Status: 404 for a file the user
	 * does not have, 403 for one the user may not import from.
	 *
	 * @param string $userId the user the open document is edited by
	 * @param string $persistentLink the link to resolve
	 * @param string $serverHost origin stored with the issued token
	 * @param int|null $openFileId the open document, which cannot be its own source
	 */
	public function resolve(string $userId, string $persistentLink, string $serverHost, ?int $openFileId = null): array {
		$fileId = $this->parsePersistentLink($persistentLink);
		if ($fileId === null || $fileId === $openFileId) {
			return ['PersistentLink' => $persistentLink, 'Status' => Http::STATUS_NOT_FOUND];
		}

		try {
			// answered under the link that was asked for
			return \array_merge($this->createLink($userId, $fileId, $serverHost), ['PersistentLink' => $persistentLink]);
		} catch (NotFoundException $e) {
			$status = Http::STATUS_NOT_FOUND;
		} catch (NotPermittedException $e) {
			$status = Http::STATUS_FORBIDDEN;
		} catch (\Exception $e) {
			$this->logger->error('Slide link: cannot issue token - {error}', ['app' => 'richdocuments', 'error' => $e->getMessage()]);
			$status = Http::STATUS_INTERNAL_SERVER_ERROR;
		}
		return ['PersistentLink' => $persistentLink, 'Status' => $status];
	}

	/**
	 * Build the link of a presentation for the user: its persistent link,
	 * WOPISrc, a read-only AccessToken, BaseFileName and LastModifiedTime.
	 *
	 * @param string $userId the user the token is issued for
	 * @param int $fileId the source presentation
	 * @param string $serverHost origin stored with the issued token
	 * @throws NotFoundException if the user does not have the file
	 * @throws NotPermittedException if the user may not import slides from it
	 * @throws \Exception if no token could be issued
	 */
	public function createLink(string $userId, int $fileId, string $serverHost): array {
		$file = $this->getUserFile($userId, $fileId);
		if ($file === null) {
			throw new NotFoundException();
		}

		$docInfo = $this->documentService->getDocumentByUserId($userId, $fileId, null);
		if ($docInfo === null || !$this->canImportFrom($docInfo)) {
			throw new NotPermittedException();
		}

		$tokenArray = $this->generateToken($fileId, $serverHost, $docInfo['owner'], $userId);

		return [
			'PersistentLink' => $this->getPersistentLink($fileId),
			'WOPISrc' => $this->getWopiSrc($fileId),
			'AccessToken' => $tokenArray['access_token'],
			'BaseFileName' => $file->getName(),
			'LastModifiedTime' => Helper::toISO8601($file->getMTime()),
		];
	}

	/**
	 * The slide library of the user: the presentations in the configured
	 * slide library folder. Sharing that folder with a group offers the
	 * library to the group.
	 *
	 * @param string $userId the user the open document is edited by
	 * @param string $serverHost origin stored with the issued tokens
	 * @param int|null $openFileId the open document, which cannot be its own source
	 * @param string[] $skip persistent links that are answered already
	 * @return array[] the links of the presentations the user may import from
	 */
	public function getDefaults(string $userId, string $serverHost, ?int $openFileId = null, array $skip = []): array {
		$libraryPath = \trim($this->appConfig->getAppValue('slide_library_folder'), '/');
		if ($libraryPath === '') {
			return [];
		}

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
			if ($fileId === $openFileId || \in_array($this->getPersistentLink($fileId), $skip, true)) {
				continue;
			}
			try {
				$links[] = $this->createLink($userId, $fileId, $serverHost);
			} catch (\Exception $e) {
				// not a source for this user, the library goes without it
				continue;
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
