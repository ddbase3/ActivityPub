<?php declare(strict_types=1);

/***************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 ***************************************************************/

namespace Base3\ActivityPub;

use Base3\CoreFoundation\Api\ICheck;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Api\IPlugin;
use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\ActivityPub\Api\IActivityPubKeyService;
use Base3\ActivityPub\Api\IActivityPubAccountService;
use Base3\ActivityPub\Service\ActivityPubKeyService;
use Base3\ActivityPub\Service\ActivityPubAccountService;

class ActivityPubPlugin implements IPlugin, ICheck {

	public function __construct(private readonly IContainer $container) {}

	// Implementation of IBase

	public static function getName(): string {
		return 'activitypubplugin';
	}

	// Implementation of IPlugin

	public function init() {
		$this->container
			->set(self::getName(), $this, IContainer::SHARED)
			->set(IActivityPubKeyService::class, fn($c) => new ActivityPubKeyService($c->get(IConfiguration::class), $c->get(IDatabase::class)), IContainer::SHARED | IContainer::NOOVERWRITE)
			->set(IActivityPubAccountService::class, fn($c) => new ActivityPubAccountService($c->get(IDatabase::class), $c->get(IActivityPubKeyService::class), $c->get(IConfiguration::class)), IContainer::SHARED | IContainer::NOOVERWRITE);
	}

	// Implementation of ICheck

	public function checkDependencies() {
		return [
			'database' => $this->container->has(IDatabase::class) ? 'Ok' : 'Missing',
			'openssl' => extension_loaded('openssl') ? 'Ok' : 'Missing'
		];
	}
}
