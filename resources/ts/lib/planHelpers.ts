import type {
	AuditReportDto,
	ExportPlanDto,
} from '../types';

export function normalizeProfileSlug(raw: string): string {
	let clean = raw.toLowerCase().trim();
	if (clean.startsWith('site-')) {
		clean = clean.slice(5);
	}
	clean = clean.replace(/[^a-z0-9-]+/g, '-').replace(/-+/g, '-').replace(/^-+|-+$/g, '');
	return clean.slice(0, 63);
}

export function buildWorkspaceTabUrl(rootUrl: string, tab: string, locationSearch = ''): string {
	const normalizedRoot = rootUrl.endsWith('/') ? rootUrl : `${rootUrl}/`;
	const path = tab === 'profiles' || tab === '' ? normalizedRoot : `${normalizedRoot}${encodeURIComponent(tab)}/`;

	if (!locationSearch) {
		return path;
	}

	const incoming = new URLSearchParams(locationSearch);
	const kept = new URLSearchParams();
	for (const shellKey of ['ws', 'modal']) {
		const val = incoming.get(shellKey);
		if (val !== null && val !== '') {
			kept.set(shellKey, val);
		}
	}

	const qs = kept.toString();
	return qs !== '' ? `${path}?${qs}` : path;
}

export function formatBytes(bytes: number): string {
	if (!Number.isFinite(bytes) || bytes <= 0) {
		return '0 B';
	}
	if (bytes < 1024) {
		return `${Math.round(bytes)} B`;
	}
	if (bytes < 1048576) {
		return `${(bytes / 1024).toFixed(1)} KB`;
	}
	if (bytes < 1073741824) {
		return `${(bytes / 1048576).toFixed(2)} MB`;
	}
	return `${(bytes / 1073741824).toFixed(2)} GB`;
}

export function estimatePlanPayloadBytes(plan: ExportPlanDto, audit: AuditReportDto): number {
	let total = 0;
	for (const dir of audit.siteDirectories) {
		if (dir.path === 'modules') {
			continue;
		}
		if (plan.siteDirectories[dir.path] ?? dir.defaultIncluded) {
			total += dir.includedBytes;
		}
	}
	if (plan.siteDirectories.modules ?? true) {
		for (const mod of audit.modules) {
			if (plan.includedModules[mod.dir] ?? mod.defaultIncluded) {
				const mode = plan.moduleSourceOverrides[mod.dir] ?? plan.packagingMode;
				total += mode === 'full' ? mod.slimBytes + mod.skippedBytes : mod.slimBytes;
			}
		}
	}
	return total;
}

export function mergePresetWithDefaults(
	presetPlan: ExportPlanDto,
	defaults: ExportPlanDto
): ExportPlanDto {
	return {
		...defaults,
		...presetPlan,
		siteDirectories:
			Object.keys(presetPlan.siteDirectories || {}).length > 0
				? presetPlan.siteDirectories
				: defaults.siteDirectories,
		statusFiles:
			Object.keys(presetPlan.statusFiles || {}).length > 0
				? presetPlan.statusFiles
				: defaults.statusFiles,
		includedModules:
			Object.keys(presetPlan.includedModules || {}).length > 0
				? presetPlan.includedModules
				: defaults.includedModules,
		tablePolicies:
			Object.keys(presetPlan.tablePolicies || {}).length > 0
				? presetPlan.tablePolicies
				: defaults.tablePolicies,
		configProperties:
			(presetPlan.configProperties || []).length > 0
				? presetPlan.configProperties
				: defaults.configProperties,
		finishTasks:
			(presetPlan.finishTasks || []).length > 0
				? presetPlan.finishTasks
				: defaults.finishTasks,
	};
}

export function countUnredactedSecrets(plan: ExportPlanDto, audit: AuditReportDto): number {
	if (!plan.scrubSecrets) {
		return audit.secrets.length;
	}
	let exposed = 0;
	const keepSet = new Set(plan.secretKeepAllowlist);
	for (const finding of audit.secrets) {
		if (keepSet.has(finding.id)) {
			exposed++;
		}
	}
	return exposed;
}
