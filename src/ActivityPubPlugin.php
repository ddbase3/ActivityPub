<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 **********************************************************************/


namespace Base3\ActivityPub;

use Base3\ActivityPub\Api\IActivityPubAccountService;
use Base3\ActivityPub\Api\IActivityPubEndpoint;
use Base3\ActivityPub\Api\IActivityPubKeyService;
use Base3\ActivityPub\Api\IActivityPubTransport;
use Base3\ActivityPub\Api\IActivityPubRepository;
use Base3\ActivityPub\Endpoint\ActivityPubEndpoint;
use Base3\ActivityPub\Federation\ActivityPubInboxService;
use Base3\ActivityPub\Federation\ActivityPubSignatureVerifier;
use Base3\ActivityPub\Federation\ActivityPubTransport;
use Base3\ActivityPub\Service\ActivityPubAccountService;
use Base3\ActivityPub\Service\ActivityPubDocuments;
use Base3\ActivityPub\Service\ActivityPubDiagnostics;
use Base3\ActivityPub\Service\ActivityPubMaintenanceActions;
use Base3\ActivityPub\Service\ActivityPubKeyService;
use Base3\ActivityPub\Service\ActivityPubPublicationService;
use Base3\ActivityPub\Service\ActivityPubRepository;
use Base3\ActivityPub\Service\ActivityPubUrl;
use Base3\ActivityPub\Service\ActivityPubWorkService;
use Base3\CoreFoundation\Api\ICheck;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Api\IPlugin;
use Base3\CoreFoundation\Api\IRequest;
use Base3\CoreFoundation\Api\IMvcView;
use Base3\CoreFoundation\Translation\Api\ITranslation;
use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Logger\Api\ILogger;
use Base3\CoreFoundation\State\Api\IStateStore;

final class ActivityPubPlugin implements IPlugin, ICheck {

	public function __construct(private readonly IContainer $container) {}
	public static function getName(): string { return 'activitypubplugin'; }

	public function init() {
		$flags = IContainer::SHARED | IContainer::NOOVERWRITE;
		$this->container
			->set(self::getName(), $this, IContainer::SHARED)
			->set(IActivityPubAccountService::class, fn($c) => new ActivityPubAccountService($c->get(IClassMap::class)), $flags)
			->set(IActivityPubKeyService::class, fn($c) => new ActivityPubKeyService($c->get(IConfiguration::class)), $flags)
			->set(ActivityPubUrl::class, fn($c) => new ActivityPubUrl($c->get(IConfiguration::class)), $flags)
			->set(ActivityPubDocuments::class, fn($c) => new ActivityPubDocuments($c->get(ActivityPubUrl::class), $c->get(IActivityPubKeyService::class), $c->get(IActivityPubRepository::class), $c->get(IActivityPubAccountService::class)), $flags)
			->set(IActivityPubRepository::class, fn($c) => new ActivityPubRepository($c->get(IDatabase::class)), $flags)
			->set(ActivityPubRepository::class, IActivityPubRepository::class, IContainer::ALIAS | IContainer::NOOVERWRITE)
			->set(IActivityPubTransport::class, fn($c) => new ActivityPubTransport($c->get(ActivityPubUrl::class), $c->get(IActivityPubKeyService::class)), $flags)
			->set(ActivityPubSignatureVerifier::class, fn($c) => new ActivityPubSignatureVerifier($c->get(IActivityPubTransport::class), $c->get(ActivityPubUrl::class)), $flags)
			->set(ActivityPubInboxService::class, fn($c) => new ActivityPubInboxService($c->get(IActivityPubAccountService::class), $c->get(ActivityPubUrl::class), $c->get(ActivityPubSignatureVerifier::class), $c->get(IActivityPubRepository::class), $c->get(ActivityPubDocuments::class)), $flags)
			->set(ActivityPubPublicationService::class, fn($c) => new ActivityPubPublicationService($c->get(IActivityPubAccountService::class), $c->get(IActivityPubKeyService::class), $c->get(ActivityPubDocuments::class), $c->get(IActivityPubRepository::class), $c->get(ActivityPubUrl::class), $c->get(IStateStore::class)), $flags)
			->set(ActivityPubWorkService::class, fn($c) => new ActivityPubWorkService($c->get(ActivityPubPublicationService::class), $c->get(IActivityPubRepository::class), $c->get(IActivityPubTransport::class), $c->get(IStateStore::class), $c->get(IActivityPubAccountService::class), $c->get(ActivityPubDocuments::class), $c->get(ILogger::class)), $flags)
			->set(ActivityPubDiagnostics::class, fn($c) => new ActivityPubDiagnostics($c->get(IActivityPubAccountService::class), $c->get(IActivityPubKeyService::class), $c->get(IActivityPubRepository::class), $c->get(ActivityPubUrl::class), $c->get(ActivityPubWorkService::class), $c->get(ActivityPubDocuments::class), $c->get(ILogger::class)), $flags)
			->set(ActivityPubMaintenanceActions::class, fn($c) => new ActivityPubMaintenanceActions($c->get(ActivityPubDiagnostics::class), $c->get(IActivityPubRepository::class), $c->get(ActivityPubUrl::class), $c->get(ActivityPubWorkService::class)), $flags)
			->set(IActivityPubEndpoint::class, fn($c) => new ActivityPubEndpoint($c->get(IRequest::class), $c->get(IActivityPubAccountService::class), $c->get(IActivityPubRepository::class), $c->get(ActivityPubUrl::class), $c->get(ActivityPubDocuments::class), $c->get(ActivityPubInboxService::class), $c->get(ILogger::class), $c->get(IMvcView::class), $c->get(ITranslation::class)), $flags);
	}

	public function checkDependencies() {
		return [
			'database' => $this->container->has(IDatabase::class) ? 'Ok' : 'Missing',
			'state' => $this->container->has(IStateStore::class) ? 'Ok' : 'Missing',
			'php_8_2' => PHP_VERSION_ID >= 80200 ? 'Ok' : 'Missing',
			'openssl' => extension_loaded('openssl') ? 'Ok' : 'Missing',
			'curl' => extension_loaded('curl') ? 'Ok' : 'Missing'
		];
	}
}
