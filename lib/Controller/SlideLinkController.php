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

namespace OCA\Richdocuments\Controller;

use OCA\Richdocuments\SlideLinkService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Serves the file chooser of the slide import pane of Collabora Online: turns
 * the presentation the user picked into a link that is registered with the
 * Collabora Online server.
 */
class SlideLinkController extends Controller {
	/**
	 * @var IUserSession
	 */
	private $userSession;

	/**
	 * @var IRootFolder
	 */
	private $rootFolder;

	/**
	 * @var SlideLinkService
	 */
	private $slideLinkService;

	public function __construct(
		string $appName,
		IRequest $request,
		IUserSession $userSession,
		IRootFolder $rootFolder,
		SlideLinkService $slideLinkService
	) {
		parent::__construct($appName, $request);
		$this->userSession = $userSession;
		$this->rootFolder = $rootFolder;
		$this->slideLinkService = $slideLinkService;
	}

	/**
	 * @NoAdminRequired
	 *
	 * Create the link of a presentation the logged in user picked.
	 *
	 * @param string $path path of the picked file in the user's files
	 */
	public function create($path): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null || !$this->slideLinkService->isEnabled()) {
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}
		if (!\is_string($path) || $path === '') {
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		}

		try {
			$file = $this->rootFolder->getUserFolder($user->getUID())->get($path);
		} catch (NotFoundException $e) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}
		if (!($file instanceof File)) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}

		$fileId = $file->getId();
		$persistentLink = $this->slideLinkService->getPersistentLink($fileId);

		// the origin the token is bound to, as for any other session of the user
		$serverHost = $this->request->getHeader('ORIGIN');
		if (!$serverHost) {
			$serverHost = $this->request->getServerProtocol() . '://' . $this->request->getServerHost();
		}

		$link = $this->slideLinkService->createLink($user->getUID(), $fileId, $persistentLink, $serverHost);
		if (isset($link['Status'])) {
			return new JSONResponse([], $link['Status']);
		}

		return new JSONResponse(['Link' => $link], Http::STATUS_OK);
	}
}
