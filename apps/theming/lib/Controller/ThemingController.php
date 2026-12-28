<?php

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Controller;

use InvalidArgumentException;
use OCA\Theming\IconBuilder;
use OCA\Theming\ImageManager;
use OCA\Theming\ITheme;
use OCA\Theming\Service\ThemesService;
use OCA\Theming\Settings\Admin;
use OCA\Theming\ThemingDefaults;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\NoSameSiteCookieRequired;
use OCP\AppFramework\Http\Attribute\NoTwoFactorRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\FileDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Services\IAppConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\IL10N;
use OCP\INavigationManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * Class ThemingController
 *
 * handle ajax requests to update the theme
 *
 * @package OCA\Theming\Controller
 */
class ThemingController extends Controller {
	public const VALID_UPLOAD_KEYS = ['header', 'logo', 'logoheader', 'background', 'favicon'];

	public function __construct(
		string $appName,
		IRequest $request,
		private IConfig $config,
		private IAppConfig $appConfig,
		private ThemingDefaults $themingDefaults,
		private IL10N $l10n,
		private IURLGenerator $urlGenerator,
		private IAppManager $appManager,
		private ImageManager $imageManager,
		private ThemesService $themesService,
		private INavigationManager $navigationManager,
		private IEventDispatcher $eventDispatcher,
		private IconBuilder $iconBuilder,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * @throws NotPermittedException
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	public function updateStylesheet(string $setting, string $value): DataResponse {
		$value = trim($value);
		$error = null;
		$saved = false;
		switch ($setting) {
			case 'name':
				if (strlen($value) > 250) {
					$error = $this->l10n->t('The given name is too long');
				}
				break;
			case 'url':
				if (strlen($value) > 500) {
					$error = $this->l10n->t('The given web address is too long');
				}
				if ($value !== '' && !$this->isValidUrl($value)) {
					$error = $this->l10n->t('The given web address is not a valid URL');
				}
				break;
			case 'legalNoticeUrl':
				$setting = 'imprintUrl';
				// no break
			case 'imprintUrl':
				if (strlen($value) > 500) {
					$error = $this->l10n->t('The given legal notice address is too long');
				}
				if ($value !== '' && !$this->isValidUrl($value)) {
					$error = $this->l10n->t('The given legal notice address is not a valid URL');
				}
				break;
			case 'privacyPolicyUrl':
				$setting = 'privacyUrl';
				// no break
			case 'privacyUrl':
				if (strlen($value) > 500) {
					$error = $this->l10n->t('The given privacy policy address is too long');
				}
				if ($value !== '' && !$this->isValidUrl($value)) {
					$error = $this->l10n->t('The given privacy policy address is not a valid URL');
				}
				break;
			case 'slogan':
				if (strlen($value) > 500) {
					$error = $this->l10n->t('The given slogan is too long');
				}
				break;
			case 'primaryColor':
				$setting = 'primary_color';
				// no break
			case 'primary_color':
				if (!preg_match('/^\#([0-9a-f]{3}|[0-9a-f]{6})$/i', $value)) {
					$error = $this->l10n->t('The given color is invalid');
				}
				break;
			case 'backgroundColor':
				$setting = 'background_color';
				// no break
			case 'background_color':
				if (!preg_match('/^\#([0-9a-f]{3}|[0-9a-f]{6})$/i', $value)) {
					$error = $this->l10n->t('The given color is invalid');
				}
				break;
			case 'disableUserTheming':
			case 'disable-user-theming':
				if (!in_array($value, ['yes', 'true', 'no', 'false'], true)) {
					$error = $this->l10n->t('%1$s should be true or false', ['disable-user-theming']);
				} else {
					$this->appConfig->setAppValueBool('disable-user-theming', $value === 'yes' || $value === 'true');
					$saved = true;
				}
				break;
			case 'backgroundMime':
				if ($value !== 'backgroundColor') {
					$error = $this->l10n->t('%1$s can only be set to %2$s through the API', ['backgroundMime', 'backgroundColor']);
				}
				break;
			default:
				$error = $this->l10n->t('Invalid setting key');
		}
		if ($error !== null) {
			return new DataResponse([
				'data' => [
					'message' => $error,
				],
				'status' => 'error'
			], Http::STATUS_BAD_REQUEST);
		}

		if (!$saved) {
			$this->themingDefaults->set($setting, $value);
		}
		$this->dispatchSettingUpdatedEvent($setting);

		return new DataResponse([
			'data' => [
				'message' => $this->l10n->t('Saved'),
			],
			'status' => 'success'
		]);
	}

	/**
	 * @throws NotPermittedException
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	public function updateAppMenu(string $setting, mixed $value): DataResponse {
		$error = null;
		switch ($setting) {
			case 'defaultApps':
				if (is_array($value)) {
					try {
						$this->navigationManager->setDefaultEntryIds($value);
					} catch (InvalidArgumentException $e) {
						$error = $this->l10n->t('Invalid app given');
					}
				} else {
					$error = $this->l10n->t('Invalid type for setting "defaultApp" given');
				}
				break;
			default:
				$error = $this->l10n->t('Invalid setting key');
		}
		if ($error !== null) {
			return new DataResponse([
				'data' => [
					'message' => $error,
				],
				'status' => 'error'
			], Http::STATUS_BAD_REQUEST);
		}
		$this->dispatchSettingUpdatedEvent($setting);

		return new DataResponse([
			'data' => [
				'message' => $this->l10n->t('Saved'),
			],
			'status' => 'success'
		]);
	}

	private function dispatchSettingUpdatedEvent(string $setting): void {
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'Theming setting "%s" was updated',
			['setting' => $setting],
			false,
			'theming.setting.updated',
		));
	}

	/**
	 * Check that a string is a valid http/https url.
	 * Also validates that there is no way for XSS through HTML
	 */
	private function isValidUrl(string $url): bool {
		return ((str_starts_with($url, 'http://') || str_starts_with($url, 'https://'))
			&& filter_var($url, FILTER_VALIDATE_URL) !== false)
			&& !str_contains($url, '"');
	}

	/**
	 * @throws NotPermittedException
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	public function uploadImage(): DataResponse {
		$key = $this->request->getParam('key');
		if (!in_array($key, self::VALID_UPLOAD_KEYS, true)) {
			return new DataResponse(
				[
					'data' => [
						'message' => 'Invalid key'
					],
					'status' => 'failure',
				],
				Http::STATUS_BAD_REQUEST
			);
		}
		$image = $this->request->getUploadedFile('image');
		$error = null;
		$phpFileUploadErrors = [
			UPLOAD_ERR_OK => $this->l10n->t('The file was uploaded'),
			UPLOAD_ERR_INI_SIZE => $this->l10n->t('The uploaded file exceeds the upload_max_filesize directive in php.ini'),
			UPLOAD_ERR_FORM_SIZE => $this->l10n->t('The uploaded file exceeds the MAX_FILE_SIZE directive that was specified in the HTML form'),
			UPLOAD_ERR_PARTIAL => $this->l10n->t('The file was only partially uploaded'),
			UPLOAD_ERR_NO_FILE => $this->l10n->t('No file was uploaded'),
			UPLOAD_ERR_NO_TMP_DIR => $this->l10n->t('Missing a temporary folder'),
			UPLOAD_ERR_CANT_WRITE => $this->l10n->t('Could not write file to disk'),
			UPLOAD_ERR_EXTENSION => $this->l10n->t('A PHP extension stopped the file upload'),
		];
		if (empty($image)) {
			$error = $this->l10n->t('No file uploaded');
		}
		if (!empty($image) && array_key_exists('error', $image) && $image['error'] !== UPLOAD_ERR_OK) {
			$error = $phpFileUploadErrors[$image['error']];
		}

		if ($error !== null) {
			return new DataResponse(
				[
					'data' => [
						'message' => $error
					],
					'status' => 'failure',
				],
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		try {
			$mime = $this->imageManager->updateImage($key, $image['tmp_name']);
			$this->themingDefaults->set($key . 'Mime', $mime);
		} catch (\Exception $e) {
			return new DataResponse(
				[
					'data' => [
						'message' => $e->getMessage()
					],
					'status' => 'failure',
				],
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'Theming image "%s" was uploaded',
			['key' => $key],
			false,
			'theming.image.uploaded',
		));

		$name = $image['name'];

		return new DataResponse(
			[
				'data'
					=> [
						'name' => $name,
						'url' => $this->imageManager->getImageUrl($key),
						'message' => $this->l10n->t('Saved'),
					],
				'status' => 'success'
			]
		);
	}

	/**
	 * Revert setting to default value
	 *
	 * @param string $setting setting which should be reverted
	 * @return DataResponse
	 * @throws NotPermittedException
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	public function undo(string $setting): DataResponse {
		$setting = match ($setting) {
			'primaryColor' => 'primary_color',
			'backgroundColor' => 'background_color',
			'legalNoticeUrl' => 'imprintUrl',
			'privacyPolicyUrl' => 'privacyUrl',
			default => $setting,
		};
		$value = $this->themingDefaults->undo($setting);
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'Theming setting "%s" was reset to its default value',
			['setting' => $setting],
			false,
			'theming.setting.reset',
		));

		return new DataResponse(
			[
				'data'
					=> [
						'value' => $value,
						'message' => $this->l10n->t('Saved'),
					],
				'status' => 'success'
			]
		);
	}

	/**
	 * Revert all theming settings to their default values
	 *
	 * @return DataResponse
	 * @throws NotPermittedException
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	public function undoAll(): DataResponse {
		$this->themingDefaults->undoAll();
		$this->navigationManager->setDefaultEntryIds([]);
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'All theming settings were reset to their default values',
			[],
			false,
			'theming.setting.reset',
		));

		return new DataResponse(
			[
				'data'
					=> [
						'message' => $this->l10n->t('Saved'),
					],
				'status' => 'success'
			]
		);
	}

	/**
	 * @NoSameSiteCookieRequired
	 *
	 * Get an image
	 *
	 * @param string $key Key of the image
	 * @param bool $useSvg Return image as SVG
	 * @return FileDisplayResponse<Http::STATUS_OK, array{}>|NotFoundResponse<Http::STATUS_NOT_FOUND, array{}>
	 * @throws NotPermittedException
	 *
	 * 200: Image returned
	 * 404: Image not found
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	public function getImage(string $key, bool $useSvg = true) {
		try {
			$useSvg = $useSvg && $this->imageManager->canConvert('SVG');
			$file = $this->imageManager->getImage($key, $useSvg);
		} catch (NotFoundException $e) {
			return new NotFoundResponse();
		}

		$response = new FileDisplayResponse($file);
		$csp = new ContentSecurityPolicy();
		$csp->allowInlineStyle();
		$response->setContentSecurityPolicy($csp);
		$response->cacheFor(3600);
		// The original stored file has no extension (e.g. "logo"), so getMimeType() returns
		// application/octet-stream for it. Use the config-stored MIME type for the original
		// file, and getMimeType() only for converted files which have a proper extension.
		$mimeType = $file->getName() === $key
			? $this->appConfig->getAppValueString($key . 'Mime', '')
			: $file->getMimeType();
		$response->addHeader('Content-Type', $mimeType);
		$response->addHeader('Content-Disposition', 'attachment; filename="' . $key . '"');
		return $response;
	}

	/**
	 * The color scheme a theme declares through its color-scheme meta, if any
	 */
	private function getColorScheme(ITheme $theme): ?string {
		foreach ($theme->getMeta() as $meta) {
			if (($meta['name'] ?? null) === 'color-scheme' && isset($meta['content'])) {
				return $meta['content'];
			}
		}
		return null;
	}

	/**
	 * Get the CSS stylesheet for a theme
	 *
	 * @param string $themeId ID of the theme
	 * @param bool $plain Let the browser decide the CSS priority
	 * @param bool $withCustomCss Include custom CSS
	 * @return DataDisplayResponse<Http::STATUS_OK, array{Content-Type: 'text/css'}>|NotFoundResponse<Http::STATUS_NOT_FOUND, array{}>
	 *
	 * 200: Stylesheet returned
	 * 404: Theme not found
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoTwoFactorRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[NoSameSiteCookieRequired]
	public function getThemeStylesheet(string $themeId, bool $plain = false, bool $withCustomCss = false) {
		$themes = $this->themesService->getThemes();
		if (!in_array($themeId, array_keys($themes), true)) {
			return new NotFoundResponse();
		}

		$theme = $themes[$themeId];
		$customCss = $theme->getCustomCss();

		// Generate variables
		$themeVariables = $theme->getCSSVariables();
		if (!$plain && $theme->getType() !== ITheme::TYPE_FONT) {
			// Scoped color themes must not reset the font set by the font theme
			$themeVariables = array_diff_key($themeVariables, ['--font-face' => true]);
		}
		$variables = '';
		foreach ($themeVariables as $variable => $value) {
			$variables .= "$variable:$value; ";
		};

		// Color themes also set the native color scheme, so form controls,
		// scrollbars and light-dark() follow the theme instead of the OS
		$colorScheme = $this->getColorScheme($theme);
		if ($colorScheme !== null) {
			$variables .= "color-scheme:$colorScheme; ";
		}

		// If plain is set, the browser decides of the css priority
		if ($plain) {
			$css = ":root { $variables } " . $customCss;
		} else {
			// If not set, we'll rely on the body class
			// We need to separate @-rules from normal selectors, as they can't be nested
			// This is a replacement for the SCSS compiler that did this automatically before f1448fcf0777db7d4254cb0a3ef94d63be9f7a24
			// We need a better way to handle this, but for now we just remove comments and split the at-rules
			// from the rest of the CSS.
			$customCssWithoutComments = preg_replace('!/\*.*?\*/!s', '', $customCss);
			$customCssWithoutComments = preg_replace('!//.*!', '', $customCssWithoutComments);
			preg_match_all('/(@[^{]+{(?:[^{}]*|(?R))*})/', $customCssWithoutComments, $atRules);
			$atRulesCss = implode('', $atRules[0]);
			$scopedCss = preg_replace('/(@[^{]+{(?:[^{}]*|(?R))*})/', '', $customCssWithoutComments);

			$css = "$atRulesCss [data-theme-$themeId] { $variables $scopedCss }";

			// The theme attributes are on the body, but the viewport (page scrollbar
			// and background) follows the root element
			if ($colorScheme !== null) {
				$css .= " :root:has(> body[data-theme-$themeId]) { color-scheme:$colorScheme; }";
			}
		}

		try {
			$response = new DataDisplayResponse($css, Http::STATUS_OK, ['Content-Type' => 'text/css']);
			$response->cacheFor(86400);
			return $response;
		} catch (NotFoundException $e) {
			return new NotFoundResponse();
		}
	}

	/**
	 * Type and size of the icon returned by IconController::getTouchIcon()
	 *
	 * @return array{type: string, sizes: string}
	 */
	private function getTouchIconFormat(): array {
		if ($this->imageManager->canConvert('PNG')) {
			// the uploaded favicon or the generated touch icon
			$size = $this->imageManager->hasImage('favicon') ? $this->iconBuilder->getUploadedTouchIconSize() : null;
			$size ??= 512;
			return ['type' => 'image/png', 'sizes' => $size . 'x' . $size];
		}
		if (!$this->imageManager->hasImage('favicon')) {
			$size = getimagesize(\OC::$SERVERROOT . '/core/img/favicon-touch.png');
			return ['type' => 'image/png', 'sizes' => $size === false ? 'any' : $size[0] . 'x' . $size[1]];
		}
		// without Imagick the uploaded favicon is returned as it is
		$type = $this->imageManager->getImageMime('favicon');
		if ($this->imageManager->isSvgImage('favicon')) {
			return ['type' => $type, 'sizes' => 'any'];
		}
		try {
			$size = getimagesizefromstring($this->imageManager->getImage('favicon')->getContent());
		} catch (NotFoundException|NotPermittedException $e) {
			$size = false;
		}
		return ['type' => $type, 'sizes' => $size === false ? 'any' : $size[0] . 'x' . $size[1]];
	}

	/**
	 * Icons of the web app manifest
	 *
	 * An uploaded SVG favicon is listed first, followed by a PNG image for
	 * browsers that do not support SVG icons. The uploaded favicon is used
	 * without a background, the touch icon with its background is only used
	 * if the favicon can not be rendered or is too small.
	 *
	 * @return list<array{src: non-empty-string, type: string, sizes: string}>
	 */
	private function getManifestIcons(string $app, string $cacheBusterValue): array {
		$touchIcon = fn (): array => [
			'src' => $this->urlGenerator->linkToRoute('theming.Icon.getTouchIcon', ['app' => $app]) . '?v=' . $cacheBusterValue,
			...$this->getTouchIconFormat(),
		];
		if (!$this->imageManager->hasImage('favicon')) {
			return [$touchIcon()];
		}
		$icons = [];
		$isSvg = $this->imageManager->isSvgImage('favicon');
		if ($isSvg) {
			$icons[] = [
				'src' => $this->urlGenerator->linkToRoute('theming.Icon.getFavicon', ['app' => $app]) . '?v=' . $cacheBusterValue,
				'type' => 'image/svg+xml',
				'sizes' => 'any',
			];
		}
		if ($this->imageManager->canConvert('PNG')) {
			$size = $this->iconBuilder->getUploadedManifestIconSize();
			$icons[] = $size === null ? $touchIcon() : [
				'src' => $this->urlGenerator->linkToRoute('theming.Icon.getManifestIcon') . '?v=' . $cacheBusterValue,
				'type' => 'image/png',
				'sizes' => $size . 'x' . $size,
			];
		} elseif (!$isSvg) {
			// without Imagick the touch icon is the uploaded favicon as it is
			$icons[] = $touchIcon();
		}
		return $icons;
	}

	/**
	 * Get the manifest for an app
	 *
	 * @param string $app ID of the app
	 * @psalm-suppress LessSpecificReturnStatement The content of the Manifest doesn't need to be described in the return type
	 * @return JSONResponse<Http::STATUS_OK, array{name: string, short_name: string, start_url: string, theme_color: string, background_color: string, description: string, icons: list<array{src: non-empty-string, type: string, sizes: string}>, display_override: list<string>, display: string}, array{}>|JSONResponse<Http::STATUS_NOT_FOUND, list<empty>, array{}>
	 *
	 * 200: Manifest returned
	 * 404: App not found
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'manifest')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	public function getManifest(string $app): JSONResponse {
		$cacheBusterValue = (string)$this->appConfig->getAppValueInt('cachebuster');
		if ($app === 'core' || $app === 'settings') {
			$name = $this->themingDefaults->getName();
			$shortName = $this->themingDefaults->getName();
			$startUrl = $this->urlGenerator->getBaseUrl();
			$description = $this->themingDefaults->getSlogan();
		} else {
			if (!$this->appManager->isEnabledForUser($app)) {
				$response = new JSONResponse([], Http::STATUS_NOT_FOUND);
				$response->throttle(['action' => 'manifest', 'app' => $app]);
				return $response;
			}

			$info = $this->appManager->getAppInfo($app, false, $this->l10n->getLanguageCode());
			$name = $info['name'] . ' - ' . $this->themingDefaults->getName();
			$shortName = $info['name'];
			if (str_contains($this->request->getRequestUri(), '/index.php/')) {
				$startUrl = $this->urlGenerator->getBaseUrl() . '/index.php/apps/' . $app . '/';
			} else {
				$startUrl = $this->urlGenerator->getBaseUrl() . '/apps/' . $app . '/';
			}
			$description = $info['summary'] ?? '';
		}
		$standalone = $this->config->getSystemValueBool('theming.standalone_window.enabled', true);
		/**
		 * @var string $description
		 * @var string $shortName
		 */
		$responseJS = [
			'name' => $name,
			'short_name' => $shortName,
			'start_url' => $startUrl,
			'scope' => $this->urlGenerator->getBaseUrl(),
			'theme_color' => $this->themingDefaults->getColorPrimary(),
			'background_color' => $this->themingDefaults->getColorPrimary(),
			'description' => $description,
			'icons' => $this->getManifestIcons($app, $cacheBusterValue),
			'display_override' => $standalone ? ['minimal-ui'] : [],
			'display' => $standalone ? 'standalone' : 'browser'
		];
		$response = new JSONResponse($responseJS);
		$response->cacheFor(3600);
		return $response;
	}
}
