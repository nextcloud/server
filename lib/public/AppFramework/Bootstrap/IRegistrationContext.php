<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\AppFramework\Bootstrap;

use OCP\AppFramework\IAppContainer;
use OCP\Authentication\TwoFactorAuth\IProvider;
use OCP\Calendar\ICalendarProvider;
use OCP\Capabilities\ICapability;
use OCP\Collaboration\Reference\IReferenceProvider;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Template\ICustomTemplateProvider;
use OCP\GlobalScale\IGlobalScaleService;
use OCP\IContainer;
use OCP\Mail\Provider\IProvider as IMailProvider;
use OCP\Notification\INotifier;
use OCP\Preview\IProviderV2;
use OCP\SpeechToText\ISpeechToTextProvider;
use OCP\TextProcessing\IProvider as ITextProcessingProvider;
use OCP\TextToImage\IProvider as ITextToImageProvider;
use OCP\Translation\ITranslationProvider;

/**
 * The context object passed to IBootstrap::register
 *
 * @since 20.0.0
 * @see IBootstrap::register()
 */
interface IRegistrationContext {
	/**
	 * @param string $capability
	 * @psalm-param class-string<ICapability> $capability
	 * @see IAppContainer::registerCapability
	 *
	 * @since 20.0.0
	 */
	public function registerCapability(string $capability): void;

	/**
	 * Register an implementation of \OCP\Support\CrashReport\IReporter that
	 * will receive unhandled exceptions and throwables
	 *
	 * @param string $reporterClass
	 * @psalm-param class-string<\OCP\Support\CrashReport\IReporter> $reporterClass
	 * @return void
	 * @since 20.0.0
	 */
	public function registerCrashReporter(string $reporterClass): void;

	/**
	 * Register an implementation of \OCP\Dashboard\IWidget that
	 * will handle the implementation of a dashboard widget
	 *
	 * @param string $widgetClass
	 * @psalm-param class-string<\OCP\Dashboard\IWidget> $widgetClass
	 * @return void
	 * @since 20.0.0
	 */
	public function registerDashboardWidget(string $widgetClass): void;

	/**
	 * Register a service
	 *
	 * @param string $name
	 * @param callable $factory
	 * @psalm-param callable(IContainer): mixed $factory
	 * @param bool $shared If set to true the factory result will be cached otherwise every query will call the factory again
	 *
	 * @return void
	 * @see IContainer::registerService()
	 *
	 * @since 20.0.0
	 */
	public function registerService(string $name, callable $factory, bool $shared = true): void;

	/**
	 * Shortcut for returning a service from a service under a different key,
	 * e.g. to tell the container to return a class when queried for an
	 * interface
	 *
	 * @psalm-param string|class-string $alias
	 * @psalm-param string|class-string $target
	 *
	 * @since 20.0.0
	 */
	public function registerServiceAlias(string $alias, string $target): void;

	/**
	 * @param string $name
	 * @param mixed $value
	 *
	 * @return void
	 * @see IContainer::registerParameter()
	 *
	 * @since 20.0.0
	 */
	public function registerParameter(string $name, $value): void;

	/**
	 * Register a service listener
	 *
	 * This is equivalent to calling IEventDispatcher::addServiceListener
	 *
	 * @psalm-template T of \OCP\EventDispatcher\Event
	 * @param string $event preferably the fully-qualified class name of the Event sub class to listen for
	 * @psalm-param string|class-string<T> $event preferably the fully-qualified class name of the Event sub class to listen for
	 * @param string $listener fully qualified class name (or ::class notation) of a \OCP\EventDispatcher\IEventListener that can be built by the DI container
	 * @psalm-param class-string<\OCP\EventDispatcher\IEventListener<T>> $listener fully qualified class name that can be built by the DI container
	 * @param int $priority The higher this value, the earlier an event
	 *                      listener will be triggered in the chain (defaults to 0)
	 *
	 * @see IEventDispatcher::addServiceListener()
	 *
	 * @since 20.0.0
	 */
	public function registerEventListener(string $event, string $listener, int $priority = 0): void;

	/**
	 * @param string $class
	 * @param bool $global load this middleware also for requests of other apps? Added in Nextcloud 26
	 * @psalm-param class-string<\OCP\AppFramework\Middleware> $class
	 *
	 * @return void
	 * @see IAppContainer::registerMiddleWare()
	 *
	 * @since 20.0.0
	 * @since 26.0.0 Added optional argument $global
	 */
	public function registerMiddleware(string $class, bool $global = false): void;

	/**
	 * Register a search provider for the unified search
	 *
	 * It is allowed to register more than one provider per app as the search
	 * results can go into distinct sections, e.g. "Files" and "Files shared
	 * with you" in the Files app.
	 *
	 * @param string $class
	 * @psalm-param class-string<\OCP\Search\IProvider> $class
	 *
	 * @return void
	 *
	 * @since 20.0.0
	 */
	public function registerSearchProvider(string $class): void;

	/**
	 * Register an account-scoped search provider
	 *
	 * Unlike a unified search provider, this searches on behalf of an account passed explicitly
	 * rather than the calling session, and returns structured metadata rather than display strings.
	 * `\NCU\Search\IAccountScopedSearchProvider` is currently experimental and may still change.
	 *
	 * @param string $class
	 * @psalm-param class-string<\NCU\Search\IAccountScopedSearchProvider> $class
	 *
	 * @return void
	 *
	 * @since 36.0.0
	 */
	public function registerAccountScopedSearchProvider(string $class): void;

	/**
	 * Register an alternative login option
	 *
	 * It is allowed to register more than one option per app.
	 *
	 * @param string $class
	 * @psalm-param class-string<\OCP\Authentication\IAlternativeLogin> $class
	 *
	 * @return void
	 *
	 * @since 20.0.0
	 * @deprecated 34.0.0 Use registerAlternativeLoginProvider instead.
	 */
	public function registerAlternativeLogin(string $class): void;

	/**
	 * Register an alternative login options provider
	 *
	 * It is allowed to register more than one option per app.
	 *
	 * @param class-string<\OCP\Authentication\IAlternativeLoginProvider> $class
	 *
	 * @since 34.0.0
	 */
	public function registerAlternativeLoginProvider(string $class): void;

	/**
	 * Register an initialstate provider
	 *
	 * It is allowed to register more than one provider per app.
	 *
	 * @param string $class
	 * @psalm-param class-string<\OCP\AppFramework\Services\InitialStateProvider> $class
	 *
	 * @return void
	 *
	 * @since 21.0.0
	 */
	public function registerInitialStateProvider(string $class): void;

	/**
	 * Register a well known protocol handler
	 *
	 * It is allowed to register more than one handler per app.
	 *
	 * @param string $class
	 * @psalm-param class-string<\OCP\Http\WellKnown\IHandler> $class
	 *
	 * @return void
	 *
	 * @since 21.0.0
	 */
	public function registerWellKnownHandler(string $class): void;

	/**
	 * Register a custom SpeechToText provider class that can provide transcription
	 * of audio through the OCP\SpeechToText APIs
	 *
	 * @param string $providerClass
	 * @psalm-param class-string<ISpeechToTextProvider> $providerClass
	 * @since 27.0.0
	 */
	public function registerSpeechToTextProvider(string $providerClass): void;

	/**
	 * Register a custom text processing provider class that provides a promptable language model
	 * through the OCP\TextProcessing APIs
	 *
	 * @param string $providerClass
	 * @psalm-param class-string<ITextProcessingProvider> $providerClass
	 * @since 27.1.0
	 */
	public function registerTextProcessingProvider(string $providerClass): void;

	/**
	 * Register a custom text2image provider class that provides the possibility to generate images
	 * through the OCP\TextToImage APIs
	 *
	 * @param string $providerClass
	 * @psalm-param class-string<ITextToImageProvider> $providerClass
	 * @since 28.0.0
	 */
	public function registerTextToImageProvider(string $providerClass): void;

	/**
	 * Register a custom template provider class that is able to inject custom templates
	 * in addition to the user defined ones
	 *
	 * @param string $providerClass
	 * @psalm-param class-string<ICustomTemplateProvider> $providerClass
	 * @since 21.0.0
	 */
	public function registerTemplateProvider(string $providerClass): void;

	/**
	 * Register a custom translation provider class that can provide translation
	 * between languages through the OCP\Translation APIs
	 *
	 * @param string $providerClass
	 * @psalm-param class-string<ITranslationProvider> $providerClass
	 * @since 21.0.0
	 */
	public function registerTranslationProvider(string $providerClass): void;

	/**
	 * Register an INotifier class
	 *
	 * @param string $notifierClass
	 * @psalm-param class-string<INotifier> $notifierClass
	 * @since 22.0.0
	 */
	public function registerNotifierService(string $notifierClass): void;

	/**
	 * Register a two-factor provider
	 *
	 * @param string $twoFactorProviderClass
	 * @psalm-param class-string<IProvider> $twoFactorProviderClass
	 * @since 22.0.0
	 */
	public function registerTwoFactorProvider(string $twoFactorProviderClass): void;

	/**
	 * Register a preview provider
	 *
	 * It is allowed to register more than one provider per app.
	 *
	 * @param string $previewProviderClass
	 * @param string $mimeTypeRegex
	 * @psalm-param class-string<IProviderV2> $previewProviderClass
	 * @since 23.0.0
	 */
	public function registerPreviewProvider(string $previewProviderClass, string $mimeTypeRegex): void;

	/**
	 * Register a calendar provider
	 *
	 * @param string $class
	 * @psalm-param class-string<ICalendarProvider> $class
	 * @since 23.0.0
	 */
	public function registerCalendarProvider(string $class): void;

	/**
	 * Register a reference provider
	 *
	 * @param string $class
	 * @psalm-param class-string<IReferenceProvider> $class
	 * @since 25.0.0
	 */
	public function registerReferenceProvider(string $class): void;

	/**
	 * Register a provider of file and folder attributes, served over WebDAV
	 * and by the node serializer alike.
	 * `\NCU\Files\NodeAttributes\INodeAttributeProvider` is currently experimental,
	 * this method may change along with it until the interface is stable.
	 *
	 * @param string $class
	 * @psalm-param class-string<\NCU\Files\NodeAttributes\INodeAttributeProvider> $class
	 * @param list<string> $attributes the attributes the provider serves, in Clark notation, e.g. `{http://nextcloud.org/ns}has-preview`
	 * @since 36.0.0
	 */
	public function registerNodeAttributeProvider(string $class, array $attributes): void;

	/**
	 * Register an implementation of \OCP\Profile\ILinkAction that
	 * will handle the implementation of a profile link action
	 *
	 * @param string $actionClass
	 * @psalm-param class-string<\OCP\Profile\ILinkAction> $actionClass
	 * @return void
	 * @since 23.0.0
	 */
	public function registerProfileLinkAction(string $actionClass): void;

	/**
	 * Register the backend of the Talk app
	 *
	 * This service must only be used by the Talk app
	 *
	 * @param string $backend
	 * @return void
	 * @since 24.0.0
	 */
	public function registerTalkBackend(string $backend): void;

	/**
	 * Register a resource backend for the DAV server
	 *
	 * @param class-string<\OCP\Calendar\Resource\IBackend> $class
	 * @since 24.0.0
	 */
	public function registerCalendarResourceBackend(string $class): void;

	/**
	 * Register a room backend for the DAV server
	 *
	 * @param class-string<\OCP\Calendar\Room\IBackend> $class
	 * @since 24.0.0
	 */
	public function registerCalendarRoomBackend(string $class): void;

	/**
	 * @param class-string<\OCP\Teams\ITeamResourceProvider> $class
	 * @since 29.0.0
	 */
	public function registerTeamResourceProvider(string $class): void;

	/**
	 * Register an implementation of \OCP\UserMigration\IMigrator that
	 * will handle the implementation of a migrator
	 *
	 * @param string $migratorClass
	 * @psalm-param class-string<\OCP\UserMigration\IMigrator> $migratorClass
	 * @return void
	 * @since 24.0.0
	 */
	public function registerUserMigrator(string $migratorClass): void;

	/**
	 * Announce methods of classes that may contain sensitive values, which
	 * should be obfuscated before being logged.
	 *
	 * @param string $class
	 * @param string[] $methods
	 * @return void
	 * @since 25.0.0
	 * @deprecated 36.0.0 use \SensitiveParameter attribute instead
	 */
	public function registerSensitiveMethods(string $class, array $methods): void;

	/**
	 * Register an implementation of IPublicShareTemplateProvider.
	 *
	 * @param string $class
	 * @psalm-param class-string<\OCP\Share\IPublicShareTemplateProvider> $class
	 * @return void
	 * @since 26.0.0
	 */
	public function registerPublicShareTemplateProvider(string $class): void;

	/**
	 * Register an implementation of \OCP\SetupCheck\ISetupCheck that
	 * will handle the implementation of a setup check
	 *
	 * @param class-string<\OCP\SetupCheck\ISetupCheck> $setupCheckClass
	 * @since 28.0.0
	 */
	public function registerSetupCheck(string $setupCheckClass): void;

	/**
	 * Register an implementation of \OCP\SystemReport\ISystemReportSection that
	 * will contribute a section to the system report
	 *
	 * @param class-string<\OCP\SystemReport\ISystemReportSection> $sectionClass
	 * @since 36.0.0
	 */
	public function registerSystemReportSection(string $sectionClass): void;

	/**
	 * Register an implementation of \OCP\Settings\IDeclarativeSettings that
	 * will handle the implementation of declarative settings
	 *
	 * @param string $declarativeSettingsClass
	 * @psalm-param class-string<\OCP\Settings\IDeclarativeSettingsForm> $declarativeSettingsClass
	 * @return void
	 * @since 29.0.0
	 */
	public function registerDeclarativeSettings(string $declarativeSettingsClass): void;

	/**
	 * Register an implementation of \OCP\TaskProcessing\IProvider that
	 * will handle the implementation of task processing
	 *
	 * @param string $taskProcessingProviderClass
	 * @psalm-param class-string<\OCP\TaskProcessing\IProvider> $taskProcessingProviderClass
	 * @return void
	 * @since 30.0.0
	 */
	public function registerTaskProcessingProvider(string $taskProcessingProviderClass): void;

	/**
	 * Register an implementation of \OCP\TaskProcessing\ITaskType that
	 * will handle the implementation of a task processing type
	 *
	 * @param string $taskProcessingTaskTypeClass
	 * @psalm-param class-string<\OCP\TaskProcessing\ITaskType> $taskProcessingTaskTypeClass
	 * @return void
	 * @since 30.0.0
	 */
	public function registerTaskProcessingTaskType(string $taskProcessingTaskTypeClass): void;

	/**
	 * Register an implementation of \OCP\Files\Conversion\IConversionProvider
	 * that will handle the conversion of files from one MIME type to another
	 *
	 * @param string $class
	 * @psalm-param class-string<\OCP\Files\Conversion\IConversionProvider> $class
	 *
	 * @return void
	 *
	 * @since 31.0.0
	 */
	public function registerFileConversionProvider(string $class): void;

	/**
	 * Register a mail provider
	 *
	 * @param string $class
	 * @psalm-param class-string<IMailProvider> $class
	 * @since 30.0.0
	 */
	public function registerMailProvider(string $class): void;

	/**
	 * Register an implementation of \OCP\Config\Lexicon\IConfigLexicon that
	 * will handle the config lexicon
	 *
	 * @param string $configLexiconClass
	 *
	 * @psalm-param class-string<\OCP\Config\Lexicon\ILexicon> $configLexiconClass
	 * @since 31.0.0
	 */
	public function registerConfigLexicon(string $configLexiconClass): void;

	/**
	 * Register an implementation of {@see IGlobalScaleService}.
	 *
	 * @param class-string<IGlobalScaleService> $globalScaleServiceClass
	 * @since 34.0.3
	 */
	public function registerGlobalScaleService(string $globalScaleServiceClass): void;

	/**
	 * Register a type of resource the app owns
	 *
	 * `\NCU\Resource\IResourceType` is currently experimental and may still change.
	 *
	 * @psalm-param class-string<\NCU\Resource\IResourceType> $class
	 * @since 36.0.0
	 */
	public function registerResourceType(string $class): void;

	/**
	 * Register a permission that can be allowed or restricted on resources
	 *
	 * `\NCU\Resource\Permission\IPermission` is currently experimental and may still change.
	 *
	 * @psalm-param class-string<\NCU\Resource\Permission\IPermission> $class
	 * @since 36.0.0
	 */
	public function registerResourcePermission(string $class): void;

	/**
	 * Register a provider that restricts permissions on resources of other apps
	 *
	 * `\NCU\Resource\Permission\IRestrictionProvider` is currently experimental and may still change.
	 *
	 * @psalm-param class-string<\NCU\Resource\Permission\IRestrictionProvider> $class
	 * @since 36.0.0
	 */
	public function registerResourceRestrictionProvider(string $class): void;

	/**
	 * Register an implementation of \OCP\App\IAppAccessFilter that restricts
	 * which enabled apps a user can access.
	 *
	 * @param class-string<\OCP\App\IAppAccessFilter> $appAccessFilterClass
	 * @since 33.0.10
	 */
	public function registerAppAccessFilter(string $appAccessFilterClass): void;

	/**
	 * Register an authtoken scope that allows to restrict authtoken access to only some controller methods within an app.
	 *
	 * @param class-string<\OCP\Authentication\Token\ITokenScopeProvider> $tokenScopeProviderClass
	 * @since 36.0.0
	 */
	public function registerTokenScopeProvider(string $tokenScopeProviderClass): void;
}
