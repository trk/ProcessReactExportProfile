import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { relative, resolve } from 'node:path';
import {
	buildWorkspaceTabUrl,
	countUnredactedSecrets,
	estimatePlanPayloadBytes,
	formatBytes,
	mergePresetWithDefaults,
	normalizeProfileSlug,
} from '../../resources/ts/lib/planHelpers.ts';
import type { AuditReportDto, ExportPlanDto } from '../../resources/ts/types.ts';

function samplePlan(): ExportPlanDto {
	return {
		name: 'starter-profile',
		title: 'Starter Profile',
		summary: 'Sample summary',
		version: '1.0.0',
		screenshotPath: '',
		preserveExistingScreenshot: true,
		target: 'both',
		packagingMode: 'slim',
		includeConfigDevExample: true,
		includeComposerManifest: true,
		siteDirectories: { templates: true, seeders: false },
		statusFiles: { 'init.php': true },
		includedModules: { React: true, TracyDebugger: false },
		moduleSourceOverrides: {},
		customExclusions: [],
		preserveModernEngine: true,
		tablePolicies: { pages: 'data', caches: 'schema_only' },
		extras: [],
		scrubSecrets: true,
		secretKeepAllowlist: [],
		applyContributorRowFilters: true,
		pruneOrphanAssets: true,
		configProperties: ['timezone'],
		finishTasks: ['clear_caches'],
		customFinishPhp: '',
	};
}

function sampleAudit(): AuditReportDto {
	return {
		environment: {
			phpVersion: '8.5.12',
			processwireVersion: '3.0.276',
			dbEngine: 'InnoDB',
			dbCharset: 'utf8mb4',
			zipExtensionAvailable: true,
			exportDirWritable: true,
			downModeActive: false,
		},
		siteDirectories: [
			{
				path: 'templates',
				label: 'Templates',
				description: '',
				defaultIncluded: true,
				includedFiles: 10,
				includedBytes: 20480,
				includedFormatted: '20 KB',
				skippedFiles: 0,
				skippedBytes: 0,
				skippedFormatted: '0 B',
			},
			{
				path: 'seeders',
				label: 'Seeders',
				description: '',
				defaultIncluded: false,
				includedFiles: 2,
				includedBytes: 102400,
				includedFormatted: '100 KB',
				skippedFiles: 0,
				skippedBytes: 0,
				skippedFormatted: '0 B',
			},
		],
		statusFiles: [],
		modules: [
			{
				dir: 'React',
				installed: true,
				hasVendor: false,
				hasDist: true,
				defaultIncluded: true,
				excludeReason: '',
				slimFiles: 5,
				slimBytes: 40960,
				slimFormatted: '40 KB',
				skippedFiles: 0,
				skippedBytes: 0,
				skippedFormatted: '0 B',
			},
		],
		tables: [],
		configDiffs: [],
		secrets: [
			{
				id: 'module:WireMailPHPMailer:Password',
				source: 'module',
				location: 'modules.data',
				key: 'Password',
				maskedPreview: '••••',
				reason: 'Password',
				defaultScrub: true,
			},
		],
		orphanAssets: { orphanPageAssetDirs: [], contributorOrphans: {}, totalOrphanDirs: 0 },
		warnings: [],
		metrics: {
			estimatedPayloadBytes: 61440,
			estimatedPayloadFormatted: '60 KB',
			junkSavedBytes: 0,
			junkSavedFormatted: '0 B',
			junkSavedFiles: 0,
			tableCount: 1,
			secretCount: 1,
			warningCount: 0,
		},
	};
}

describe('ProcessReactExportProfile planHelpers & translation contract', () => {
	it('normalizes profile slugs and strips leading site- prefix', () => {
		assert.equal(normalizeProfileSlug('site-My Agency Starter!!'), 'my-agency-starter');
		assert.equal(normalizeProfileSlug('  Client_Handoff_2026  '), 'client-handoff-2026');
	});

	it('formats byte units cleanly', () => {
		assert.equal(formatBytes(0), '0 B');
		assert.equal(formatBytes(1536), '1.5 KB');
		assert.equal(formatBytes(2 * 1024 * 1024), '2.00 MB');
	});

	it('estimates payload and unredacted secret counts accurately across slim and full packaging modes', () => {
		const plan = samplePlan();
		const audit = sampleAudit();
		audit.modules[0].skippedBytes = 10240;
		assert.equal(estimatePlanPayloadBytes(plan, audit), 20480 + 40960);

		plan.packagingMode = 'full';
		assert.equal(estimatePlanPayloadBytes(plan, audit), 20480 + 40960 + 10240);

		plan.moduleSourceOverrides = { React: 'slim' };
		assert.equal(estimatePlanPayloadBytes(plan, audit), 20480 + 40960);

		assert.equal(countUnredactedSecrets(plan, audit), 0);
		plan.secretKeepAllowlist = ['module:WireMailPHPMailer:Password'];
		assert.equal(countUnredactedSecrets(plan, audit), 1);
		plan.scrubSecrets = false;
		assert.equal(countUnredactedSecrets(plan, audit), 1);
	});

	it('preserves default discovery maps when applying minimal preset plans', () => {
		const defaults = samplePlan();
		const minimalPreset: ExportPlanDto = {
			...defaults,
			name: 'client-handoff',
			siteDirectories: {},
			includedModules: {},
			tablePolicies: {},
		};
		const merged = mergePresetWithDefaults(minimalPreset, defaults);
		assert.equal(merged.name, 'client-handoff');
		assert.deepEqual(merged.siteDirectories, defaults.siteDirectories);
		assert.deepEqual(merged.includedModules, defaults.includedModules);
		// Merging preset with clean defaults does not inherit stale manual edits from another working copy
		const mutatedWorkingPlan: ExportPlanDto = {
			...defaults,
			title: 'Manual Override Title',
			siteDirectories: { templates: false, seeders: true },
		};
		const cleanMerged = mergePresetWithDefaults(minimalPreset, defaults);
		assert.notEqual(cleanMerged.title, mutatedWorkingPlan.title);
		assert.deepEqual(cleanMerged.siteDirectories, defaults.siteDirectories);
	});

	it('builds workspace tab URLs keeping only ws and modal shell params while stripping refresh=1', () => {
		const root = '/processwire/setup/react-export-profile/';
		assert.equal(buildWorkspaceTabUrl(root, 'profiles', '?refresh=1&ws=1&foo=bar'), `${root}?ws=1`);
		assert.equal(buildWorkspaceTabUrl(root, 'builder', '?ws=1&modal=1&refresh=1'), `${root}builder/?ws=1&modal=1`);
		assert.equal(buildWorkspaceTabUrl(root, 'presets', '?refresh=1'), `${root}presets/`);
		assert.equal(buildWorkspaceTabUrl('/processwire/setup/react-export-profile', 'builder', ''), `${root}builder/`);
	});

	it('keeps every t() translation key referenced in TS/TSX backed by ProcessReactExportProfile.module.php', () => {
		const moduleRoot = resolve(import.meta.dirname, '../..');
		const phpSource = readFileSync(resolve(moduleRoot, 'ProcessReactExportProfile.module.php'), 'utf8');

		const collectTsFiles = (dir: string): string[] => {
			const files: string[] = [];
			for (const entry of readdirSync(dir, { withFileTypes: true })) {
				const fullPath = resolve(dir, entry.name);
				if (entry.isDirectory()) {
					files.push(...collectTsFiles(fullPath));
				} else if (entry.isFile() && (entry.name.endsWith('.ts') || entry.name.endsWith('.tsx'))) {
					files.push(fullPath);
				}
			}
			return files.sort();
		};

		const tsFiles = collectTsFiles(resolve(moduleRoot, 'resources/ts'));
		assert.ok(tsFiles.length >= 10, 'Expected TS/TSX source files under resources/ts');

		let verifiedKeys = 0;
		for (const fullPath of tsFiles) {
			const rel = relative(moduleRoot, fullPath).replace(/\\/g, '/');
			const content = readFileSync(fullPath, 'utf8');
			const matches = content.matchAll(/\bt\(\s*['"]([a-zA-Z0-9_]+\.[a-zA-Z0-9_]+)['"]/g);
			for (const match of matches) {
				const [section, key] = match[1].split('.');
				assert.ok(
					phpSource.includes(`'${section}' =>`),
					`Translation section '${section}' for '${match[1]}' in ${rel} must exist in ProcessReactExportProfile::___translations()`
				);
				assert.ok(
					phpSource.includes(`'${key}' =>`),
					`Translation key '${match[1]}' in ${rel} must exist in ProcessReactExportProfile::___translations()`
				);
				verifiedKeys++;
			}
		}
		assert.ok(verifiedKeys > 0, 'Expected at least one t() translation key across resources/ts');
	});

	it('uses canonical @pw/react/ui Combobox and @pw/react/fields Segmented/Tags controls without legacy Select/Textarea workarounds', () => {
		const moduleRoot = resolve(import.meta.dirname, '../..');
		const builderSource = readFileSync(resolve(moduleRoot, 'resources/ts/panels/BuilderPanel.tsx'), 'utf8');
		assert.match(builderSource, /\bCombobox\b/);
		assert.match(builderSource, /ensureExtraFieldsLoaded/);
		assert.doesNotMatch(builderSource, /from\s+['"]@pw\/react\/ui['"][^;]*\bSelect\b/);

		for (const tabFile of [
			'resources/ts/panels/builder/IdentityTab.tsx',
			'resources/ts/panels/builder/ModulesTab.tsx',
			'resources/ts/panels/builder/DatabaseTab.tsx',
		]) {
			const src = readFileSync(resolve(moduleRoot, tabFile), 'utf8');
			assert.match(src, /<Fields\.SegmentedFieldControl/, `${tabFile} must render Fields.SegmentedFieldControl`);
			assert.doesNotMatch(src, /<Select\b/, `${tabFile} must not fall back to legacy <Select>`);
		}

		const scopeSource = readFileSync(resolve(moduleRoot, 'resources/ts/panels/builder/ScopeTab.tsx'), 'utf8');
		assert.match(scopeSource, /<Fields\.TagsFieldControl/);
		assert.doesNotMatch(scopeSource, /<Textarea\b/);
	});

	it('references only icon names present in React dist/vector-icons.json', () => {
		const moduleRoot = resolve(import.meta.dirname, '../..');
		const iconAtlasPath = resolve(moduleRoot, '../React/dist/vector-icons.json');
		assert.ok(existsSync(iconAtlasPath), 'Expected site/modules/React/dist/vector-icons.json to exist');

		const atlas = JSON.parse(readFileSync(iconAtlasPath, 'utf8')) as {
			outline?: Record<string, unknown>;
			filled?: Record<string, unknown>;
			aliases?: Record<string, string>;
		};
		const validIcons = new Set<string>([
			...Object.keys(atlas.outline ?? {}),
			...Object.keys(atlas.filled ?? {}),
			...Object.keys(atlas.aliases ?? {}),
		]);
		assert.ok(validIcons.size > 100, 'Expected non-empty React vector-icons.json registry');

		const collectTsFiles = (dir: string): string[] => {
			const files: string[] = [];
			for (const entry of readdirSync(dir, { withFileTypes: true })) {
				const fullPath = resolve(dir, entry.name);
				if (entry.isDirectory()) {
					files.push(...collectTsFiles(fullPath));
				} else if (entry.isFile() && (entry.name.endsWith('.ts') || entry.name.endsWith('.tsx'))) {
					files.push(fullPath);
				}
			}
			return files.sort();
		};

		const checkedIcons: string[] = [];
		for (const fullPath of collectTsFiles(resolve(moduleRoot, 'resources/ts'))) {
			const rel = relative(moduleRoot, fullPath).replace(/\\/g, '/');
			const content = readFileSync(fullPath, 'utf8');
			for (const match of content.matchAll(/\bicon\s*(?:=|:)\s*['"]([a-z0-9-]+)['"]/g)) {
				const iconName = match[1];
				assert.ok(validIcons.has(iconName), `Unknown icon '${iconName}' in ${rel}`);
				checkedIcons.push(iconName);
			}
			for (const match of content.matchAll(/\bicon:\s*[^;\n]+\?\s*['"]([a-z0-9-]+)['"]\s*:\s*['"]([a-z0-9-]+)['"]/g)) {
				for (const iconName of [match[1], match[2]]) {
					assert.ok(validIcons.has(iconName), `Unknown ternary icon '${iconName}' in ${rel}`);
					checkedIcons.push(iconName);
				}
			}
		}

		const phpSource = readFileSync(resolve(moduleRoot, 'ProcessReactExportProfile.module.php'), 'utf8');
		for (const match of phpSource.matchAll(/'icon'\s*=>\s*['"]([a-z0-9-]+)['"]/g)) {
			const iconName = match[1];
			assert.ok(validIcons.has(iconName), `Unknown PHP icon '${iconName}' in ProcessReactExportProfile.module.php`);
			checkedIcons.push(iconName);
		}

		assert.ok(checkedIcons.length >= 20, `Expected at least 20 verified icons, checked ${checkedIcons.length}`);
	});

	it('enforces multi-shell sticky offset, non-duplicated RecordHeader subtitle, PHP code editor semantics, and focusable scroll regions', () => {
		const moduleRoot = resolve(import.meta.dirname, '../..');
		const workspaceSource = readFileSync(resolve(moduleRoot, 'resources/ts/pages/Workspace.tsx'), 'utf8');
		const recordHeaderMatch = workspaceSource.match(/const\s+recordHeader:\s*AppShellRecordHeaderProps\s*=\s*\{[\s\S]*?\n\t\};/);
		assert.ok(recordHeaderMatch, 'Expected recordHeader definition in Workspace.tsx');
		assert.doesNotMatch(recordHeaderMatch[0], /workspace\.subtitle/, 'recordHeader must not duplicate workspace.subtitle rendered by AppShell');

		const summaryRailSource = readFileSync(resolve(moduleRoot, 'resources/ts/panels/builder/SummaryRail.tsx'), 'utf8');
		assert.match(summaryRailSource, /--rw-shell-sticky-top/, 'SummaryRail must offset sticky positioning with --rw-shell-sticky-top');

		const finishTabSource = readFileSync(resolve(moduleRoot, 'resources/ts/panels/builder/ConfigFinishTab.tsx'), 'utf8');
		assert.match(finishTabSource, /<Fields\.SchemaField/);
		assert.match(finishTabSource, /editorMode:\s*'code'/);
		assert.match(finishTabSource, /codeLanguage:\s*'php'/);
		assert.doesNotMatch(finishTabSource, /<Textarea\b/);

		const collectTsFiles = (dir: string): string[] => {
			const files: string[] = [];
			for (const entry of readdirSync(dir, { withFileTypes: true })) {
				const fullPath = resolve(dir, entry.name);
				if (entry.isDirectory()) {
					files.push(...collectTsFiles(fullPath));
				} else if (entry.isFile() && (entry.name.endsWith('.ts') || entry.name.endsWith('.tsx'))) {
					files.push(fullPath);
				}
			}
			return files.sort();
		};

		for (const fullPath of collectTsFiles(resolve(moduleRoot, 'resources/ts'))) {
			const rel = relative(moduleRoot, fullPath).replace(/\\/g, '/');
			const content = readFileSync(fullPath, 'utf8');
			for (const match of content.matchAll(/<div\b([^>]*overflow-y-auto[^>]*)>/g)) {
				assert.match(
					match[1],
					/\btabIndex=\{0\}/,
					`Scrollable region with overflow-y-auto in ${rel} must include tabIndex={0} for keyboard accessibility`,
				);
			}
		}
	});
});
