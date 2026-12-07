import type { AppShellNavSection, WorkspaceSharedContext } from '@pw/react/layout';

export type ExportTarget = 'directory' | 'zip' | 'both';
export type PackagingMode = 'slim' | 'full';
export type TablePolicy = 'data' | 'schema_only' | 'exclude';

export interface CsrfTokenDto {
	name: string;
	value: string;
}

export interface FeedbackDto {
	ok: boolean;
	action: string;
	message: string;
	details?: string;
	timestamp?: string;
}

export interface VerificationCheckDto {
	id: string;
	label: string;
	passed: boolean;
	severity: 'error' | 'warning';
	detail: string;
}

export interface VerificationReportDto {
	ok: boolean;
	status: 'verified' | 'warnings' | 'failed';
	checks: VerificationCheckDto[];
	checksums: Record<string, string>;
	verifiedAt: string;
}

export interface ExportPlanDto {
	name: string;
	title: string;
	summary: string;
	version: string;
	screenshotPath: string;
	preserveExistingScreenshot: boolean;
	target: ExportTarget;
	packagingMode: PackagingMode;
	includeConfigDevExample: boolean;
	includeComposerManifest: boolean;
	siteDirectories: Record<string, boolean>;
	statusFiles: Record<string, boolean>;
	includedModules: Record<string, boolean>;
	moduleSourceOverrides: Record<string, PackagingMode>;
	customExclusions: string[];
	preserveModernEngine: boolean;
	tablePolicies: Record<string, TablePolicy>;
	extras: Array<'permissions' | 'roles' | 'users'>;
	scrubSecrets: boolean;
	secretKeepAllowlist: string[];
	applyContributorRowFilters: boolean;
	pruneOrphanAssets: boolean;
	configProperties: string[];
	finishTasks: string[];
	customFinishPhp: string;
}

export interface ProfileSummaryDto {
	slug: string;
	dirName: string;
	title: string;
	summary: string;
	version: string;
	hasDirectory: boolean;
	hasZip: boolean;
	hasManifest?: boolean;
	hasScreenshot: boolean;
	screenshotFilename: string;
	directoryBytes: number;
	directoryFormatted: string;
	zipBytes: number;
	zipFormatted: string;
	totalBytes: number;
	totalFormatted: string;
	fileCount: number;
	updatedTimestamp: number;
	updatedAt: string;
	verificationStatus: 'verified' | 'warnings' | 'failed' | 'unverified';
	verification: VerificationReportDto | null;
	checksums: Record<string, string>;
	containsUsers: boolean;
	containsUnredactedSecrets: boolean;
	packagingMode: PackagingMode;
	canQuickUpdate: boolean;
	plan: ExportPlanDto | null;
}

export interface PresetSummaryDto {
	slug: string;
	label: string;
	description: string;
	builtIn: boolean;
	updatedAt: string;
	plan: ExportPlanDto;
}

export interface SiteDirectoryAuditDto {
	path: string;
	label: string;
	description: string;
	defaultIncluded: boolean;
	includedFiles: number;
	includedBytes: number;
	includedFormatted: string;
	skippedFiles: number;
	skippedBytes: number;
	skippedFormatted: string;
}

export interface StatusFileAuditDto {
	basename: string;
	exists: boolean;
	sizeBytes: number;
	sizeFormatted: string;
	defaultIncluded: boolean;
}

export interface ModuleAuditDto {
	dir: string;
	installed: boolean;
	hasVendor: boolean;
	hasDist: boolean;
	defaultIncluded: boolean;
	excludeReason: string;
	slimFiles: number;
	slimBytes: number;
	slimFormatted: string;
	skippedFiles: number;
	skippedBytes: number;
	skippedFormatted: string;
}

export interface TableAuditDto {
	name: string;
	category: 'core' | 'field' | 'module' | 'operational' | 'test_artifact';
	rows: number;
	defaultPolicy: TablePolicy;
}

export interface ConfigDiffAuditDto {
	property: string;
	preview: string;
	isCustom: boolean;
	sensitive: boolean;
}

export interface SecretFindingDto {
	id: string;
	source: 'config' | 'module' | 'table_json';
	location: string;
	key: string;
	maskedPreview: string;
	reason: string;
	defaultScrub: boolean;
}

export interface AuditWarningDto {
	severity: 'info' | 'warning';
	code: string;
	message: string;
}

export interface ContributorFinishStepDto {
	id: string;
	label: string;
	module: string;
	method: string;
	defaultEnabled: boolean;
}

export interface AuditReportDto {
	environment: {
		phpVersion: string;
		processwireVersion: string;
		dbEngine: string;
		dbCharset: string;
		zipExtensionAvailable: boolean;
		exportDirWritable: boolean;
		downModeActive: boolean;
	};
	siteDirectories: SiteDirectoryAuditDto[];
	statusFiles: StatusFileAuditDto[];
	modules: ModuleAuditDto[];
	tables: TableAuditDto[];
	configDiffs: ConfigDiffAuditDto[];
	secrets: SecretFindingDto[];
	orphanAssets: {
		orphanPageAssetDirs: string[];
		contributorOrphans: Record<string, string[]>;
		totalOrphanDirs: number;
	};
	warnings: AuditWarningDto[];
	metrics: {
		estimatedPayloadBytes: number;
		estimatedPayloadFormatted: string;
		junkSavedBytes: number;
		junkSavedFormatted: string;
		junkSavedFiles: number;
		tableCount: number;
		secretCount: number;
		warningCount: number;
	};
}

export interface JobProgressStateDto {
	jobId: string;
	status: 'running' | 'completed' | 'failed';
	stepIndex: number;
	currentStep: string;
	percent: number;
	slug: string;
	dirName: string;
	totalFiles: number;
	totalBytes: number;
	prunedOrphanDirs: number;
	skippedJunkCount: number;
	scrubbedTables: string[];
	filteredTables: string[];
	logs: string[];
	verification: VerificationReportDto | null;
	profile: ProfileSummaryDto | null;
	error: string;
}

export interface WorkspaceProps {
	workspace: WorkspaceSharedContext;
	title: string;
	activeTab: 'profiles' | 'builder' | 'presets';
	rootUrl: string;
	actionUrl: string;
	chunkUrl: string;
	uploadUrl: string;
	downloadUrl: string;
	screenshotUrl: string;
	isDemoMode: boolean;
	isSuperuser: boolean;
	canRun: boolean;
	canDownload: boolean;
	canDelete: boolean;
	queueAvailable: boolean;
	profiles: ProfileSummaryDto[];
	presets: PresetSummaryDto[];
	navSections?: AppShellNavSection[];
	audit: AuditReportDto;
	defaultPlan: ExportPlanDto;
	contributorFinishSteps: ContributorFinishStepDto[];
	feedback: FeedbackDto | null;
	csrf: CsrfTokenDto;
}
