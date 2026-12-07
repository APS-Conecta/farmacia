<?php

declare(strict_types=1);

// Nextcloud's coding standard, as its README sets it up (rule 13 of «Estándares de código»).
require_once './vendor/autoload.php';

use Nextcloud\CodingStandard\Config;

$config = new Config();
$config
	->getFinder()
	->ignoreVCSIgnored(true)
	->notPath('build')
	->notPath('l10n')
	->notPath('src')
	// aps-common's copies, which make aps-sync writes and make aps-drift compares with the package: its src/
	// under vendor/, and the OC\Hooks\Emitter test stub.
	->notPath('vendor')
	->notPath('tests/stubs/OC/Hooks/Emitter.php')
	->in(__DIR__);
return $config;
