<?php

declare(strict_types=1);

namespace ProcessWire;

return [
	'title' => 'Export Site Profile',
	'version' => 101,
	'summary' => 'Export modern, verified ProcessWire site profiles with secret scrubbing, reusable presets, and CLI automation.',
	'author' => 'Iskender TOTOGLU',
	'href' => 'https://github.com/trk/ProcessReactExportProfile',
	'icon' => 'archive',
	'singular' => true,
	'autoload' => false,
	'reactCapabilities' => ['workspace', 'icons'],
	'useNavJSON' => true,
	'page' => [
		'name' => 'react-export-profile',
		'parent' => 'setup',
		'title' => 'Export Site Profile',
	],
	'permission' => 'react-export-profile',
	'permissions' => [
		'react-export-profile' => 'View exported site profiles and pre-flight audit reports',
		'react-export-profile-run' => 'Run site profile exports, verifications, and manage export presets',
		'react-export-profile-download' => 'Download exported site profile ZIP archives',
		'react-export-profile-delete' => 'Delete exported site profiles',
	],
	'requires' => [
		'PHP>=8.4',
		'ProcessWire>=3.0.271',
		'Inertia',
		'React>=30',
	],
];
