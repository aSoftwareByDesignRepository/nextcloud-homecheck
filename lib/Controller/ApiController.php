<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HomeCheck\Controller;

use OCA\HomeCheck\Exception\DomainException;
use OCA\HomeCheck\Service\LayoutService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\L10N\IFactory;

class ApiController extends Controller
{
	use ApiJsonTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly IGroupManager $groupManager,
		private readonly LayoutService $layouts,
		private readonly ?IFactory $l10nFactory = null,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	public function getLayout(): JSONResponse
	{
		try {
			$uid = $this->requireUid();
			return $this->ok($this->layouts->getForUser($uid));
		} catch (DomainException $e) {
			return $this->fromDomain($e);
		}
	}

	#[NoAdminRequired]
	public function putLayout(): JSONResponse
	{
		try {
			$uid = $this->requireUid();
			$layout = $this->request->getParam('layout');
			if (!is_array($layout)) {
				$raw = file_get_contents('php://input');
				if (is_string($raw) && $raw !== '') {
					try {
						$decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
						if (is_array($decoded) && isset($decoded['layout']) && is_array($decoded['layout'])) {
							$layout = $decoded['layout'];
						}
					} catch (\JsonException) {
						$layout = null;
					}
				}
			}
			if (!is_array($layout) || !isset($layout['items'])) {
				return $this->fail('layout_version', Http::STATUS_BAD_REQUEST, 'The request is incomplete or invalid — check the values and try again.');
			}
			$result = $this->layouts->saveForUser($uid, $layout);
			if (!$result['apporderSynced']) {
				$result['warning'] = 'apporder_sync_failed';
				return $this->ok($result, Http::STATUS_BAD_GATEWAY);
			}
			return $this->ok($result);
		} catch (DomainException $e) {
			return $this->fromDomain($e);
		}
	}

	#[NoAdminRequired]
	public function syncAppOrder(): JSONResponse
	{
		try {
			$uid = $this->requireUid();
			$result = $this->layouts->resyncAppOrderForUser($uid);
			if (!$result['apporderSynced']) {
				$result['warning'] = 'apporder_sync_failed';
				return $this->ok($result, Http::STATUS_BAD_GATEWAY);
			}
			return $this->ok($result);
		} catch (DomainException $e) {
			return $this->fromDomain($e);
		}
	}

	#[NoAdminRequired]
	public function defaultLanding(): JSONResponse
	{
		try {
			$uid = $this->requireUid();
			$params = $this->request->getParams();
			$raw = file_get_contents('php://input');
			if (is_string($raw) && $raw !== '') {
				try {
					$decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
					if (is_array($decoded)) {
						$params = array_merge($params, $decoded);
					}
				} catch (\JsonException) {
					// keep query/body params
				}
			}
			$hasEnable = array_key_exists('enable', $params);
			$hasDismiss = array_key_exists('dismiss', $params);
			if (!$hasEnable && !$hasDismiss) {
				return $this->fail('validation_failed', Http::STATUS_BAD_REQUEST, 'The request is incomplete or invalid — check the values and try again.');
			}
			/* Strict bool: only 1/'1'/'true'/true and 0/'0'/'false'/false are legal.
			   Garbage must be rejected — never silently coerced into a write. */
			$enable = $hasEnable ? $this->strictBool($params['enable'], 'enable') : false;
			$dismiss = $hasDismiss ? $this->strictBool($params['dismiss'], 'dismiss') : false;
			if ($dismiss && !$enable) {
				$this->layouts->dismissCta($uid);
				return $this->ok(['dismissed' => true, 'isDefaultLanding' => $this->layouts->isDefaultLanding($uid)]);
			}
			$this->layouts->setDefaultLanding($uid, $enable, $dismiss || $enable);
			return $this->ok([
				'isDefaultLanding' => $this->layouts->isDefaultLanding($uid),
				'ctaDismissed' => true,
			]);
		} catch (DomainException $e) {
			return $this->fromDomain($e);
		}
	}

	public function getAdminTemplate(): JSONResponse
	{
		try {
			$this->requireAdmin();
			return $this->ok(['template' => $this->layouts->getAdminTemplate()]);
		} catch (DomainException $e) {
			return $this->fromDomain($e);
		}
	}

	public function putAdminTemplate(): JSONResponse
	{
		try {
			$actorUid = $this->requireAdmin();
			$params = $this->request->getParams();
			$template = $this->request->getParam('template');
			$hasTemplateKey = array_key_exists('template', $params);
			if (!$hasTemplateKey) {
				$raw = file_get_contents('php://input');
				if (is_string($raw) && $raw !== '') {
					try {
						$decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
						if (is_array($decoded) && array_key_exists('template', $decoded)) {
							$template = $decoded['template'];
							$hasTemplateKey = true;
						}
					} catch (\JsonException) {
						// fall through
					}
				}
			}
			if ($hasTemplateKey && $template === null) {
				$saved = $this->layouts->saveAdminTemplate(null, $actorUid);
				return $this->ok(['template' => $saved]);
			}
			if (!is_array($template)) {
				return $this->fail('layout_version', Http::STATUS_BAD_REQUEST, 'The request is incomplete or invalid — check the values and try again.');
			}
			$saved = $this->layouts->saveAdminTemplate($template, $actorUid);
			return $this->ok(['template' => $saved]);
		} catch (DomainException $e) {
			return $this->fromDomain($e);
		}
	}

	private function strictBool(mixed $value, string $field): bool
	{
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value) && ($value === 0 || $value === 1)) {
			return $value === 1;
		}
		if (is_string($value)) {
			$v = strtolower(trim($value));
			if ($v === '1' || $v === 'true') {
				return true;
			}
			if ($v === '0' || $v === 'false') {
				return false;
			}
		}
		throw new DomainException(
			'validation_failed',
			'The request is incomplete or invalid — check the values and try again.',
			Http::STATUS_BAD_REQUEST,
		);
	}

	/**
	 * Catalog msgid → request-locale text at the API boundary. Throw sites keep
	 * stable English msgids; unit tests may construct the controller without the
	 * factory and then honestly fall back to the msgid.
	 */
	protected function localizeErrorMessage(string $msgid): string
	{
		if ($this->l10nFactory === null) {
			return $msgid;
		}
		return $this->l10nFactory->get('homecheck')->t($msgid);
	}

	private function fromDomain(DomainException $e): JSONResponse
	{
		return $this->fail($e->errorCode, $e->httpStatus, $e->getMessage(), $e->payload);
	}

	private function requireUid(): string
	{
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new DomainException('unauthorized', 'Log in again to continue.', 401);
		}
		return $user->getUID();
	}

	private function requireAdmin(): string
	{
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new DomainException('unauthorized', 'Log in again to continue.', 401);
		}
		if (!$this->groupManager->isAdmin($user->getUID())) {
			throw new DomainException('forbidden', 'You do not have permission to change these settings.', 403);
		}
		return $user->getUID();
	}
}
