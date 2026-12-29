<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 **********************************************************************/

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
if (!defined('DIR_ROOT')) define('DIR_ROOT', dirname(__DIR__, 3) . DIRECTORY_SEPARATOR);
if (!defined('DIR_PLUGIN')) define('DIR_PLUGIN', DIR_ROOT . 'plugin' . DIRECTORY_SEPARATOR);
if (!defined('DIR_TEST')) define('DIR_TEST', DIR_ROOT . 'test' . DIRECTORY_SEPARATOR);
require_once DIR_ROOT . 'bootstrap/Autoloader.php';
\Base3\Bootstrap\Autoloader::register();
