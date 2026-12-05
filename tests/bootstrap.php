<?php // __(file-not-translatable)

declare(strict_types=1);

@ini_set('memory_limit', '1G');

use ProcessWire\ProcessReactExportProfile;
use ProcessWire\ProcessWire;

$moduleRoot = dirname(__DIR__);
$projectRoot = dirname($moduleRoot, 3);
$autoloadPath = $projectRoot . '/vendor/autoload.php';

if (is_file($autoloadPath)) {
	require_once $autoloadPath;
}

if (!function_exists('ProcessWire\\wire') || ProcessWire::getCurrentInstance() === null) {
	$_SERVER['HTTP_HOST'] ??= 'localhost';
	require_once $projectRoot . '/wire/core/ProcessWire.php';
	try {
		new ProcessWire(ProcessWire::buildConfig($projectRoot));
	} catch (\Throwable $bootException) {
		if (ProcessWire::getCurrentInstance() === null) {
			throw $bootException;
		}
	}
}

$pw = ProcessWire::getCurrentInstance();
$classLoader = $pw?->classLoader ?? \ProcessWire\wire('classLoader');

$inertiaRoot = $projectRoot . '/site/modules/Inertia';
if (is_file($inertiaRoot . '/Inertia.module.php')) {
	require_once $inertiaRoot . '/Inertia.module.php';
}

$reactRoot = $projectRoot . '/site/modules/React';
if (is_file($reactRoot . '/React.module.php')) {
	require_once $reactRoot . '/React.module.php';
}

if ($classLoader) {
	if (is_dir($inertiaRoot)) {
		$classLoader->addNamespace('Totoglu\\Inertia', $inertiaRoot . '/src/');
	}
	if (is_dir($reactRoot)) {
		$classLoader->addNamespace('Totoglu\\React', $reactRoot . '/src/');
	}
}

require_once $moduleRoot . '/ProcessReactExportProfile.module.php';
(new ProcessReactExportProfile());

if (!function_exists('rpeBootReactForTesting')) {
	function rpeBootReactForTesting(): \ProcessWire\React
	{
		$pw = ProcessWire::getCurrentInstance();
		$modules = $pw?->modules;
		$react = $pw?->react;
		if (!$react instanceof \ProcessWire\React) {
			if ($modules && $modules->isInstalled('React')) {
				try {
					$installed = $modules->getModule('React', ['noPermissionCheck' => true]);
					if ($installed instanceof \ProcessWire\React) {
						$react = $installed;
					}
				} catch (\Throwable) {
				}
			}
			if (!$react instanceof \ProcessWire\React) {
				$react = new \ProcessWire\React();
				if ($pw) {
					$pw->wire($react);
				}
				$react->wired();
				$react->init();
			}
		}
		if ($modules) {
			$modules->set('React', $react);
		}
		$pw?->fuel?->set('react', $react);

		return $react;
	}
}

rpeBootReactForTesting();

if (!function_exists('rpeTestModule')) {
	function rpeTestModule(): ProcessReactExportProfile
	{
		$pw = ProcessWire::getCurrentInstance();
		rpeBootReactForTesting();

		$adminPage = $pw?->pages?->get(2);
		if ($adminPage && $adminPage->id) {
			$pw?->fuel?->set('page', $adminPage);
		}

		$module = new ProcessReactExportProfile();
		if ($pw) {
			$module->setWire($pw);
		}
		$module->init();

		return $module;
	}

	function rpeSetSuperuser(): void
	{
		$pw = ProcessWire::getCurrentInstance();
		$users = $pw?->users;
		if (!$users) {
			return;
		}
		$admin = $users->get(41);
		if (!$admin || !$admin->id) {
			$admin = $users->get('roles=superuser');
		}
		if ($admin && $admin->id) {
			$defaultLang = $pw?->languages?->getDefault();
			if ($defaultLang && $defaultLang->id) {
				$admin->setQuietly('language', $defaultLang);
			}
			$users->setCurrentUser($admin);
		}
	}

	rpeSetSuperuser();
}
