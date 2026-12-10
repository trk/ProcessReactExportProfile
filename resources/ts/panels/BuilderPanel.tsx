import type * as React from 'react';
import { sanitizeSameOriginUrl, useEffect, useMemo, useRef, useState } from '@pw/react/core';
import {
	Button,
	Card,
	CardContent,
	Input,
	Label,
	Tabs,
	TabsContent,
	TabsList,
	TabsTrigger,
} from '@pw/react/ui';
import { Fields } from '@pw/react/fields';
import { fetchGatewayJson, useTranslations } from '@pw/react/hooks';
import { getOptionalReactRuntime } from '@pw/react/optional';
import type {
	AuditReportDto,
	ContributorFinishStepDto,
	CsrfTokenDto,
	ExportPlanDto,
	JobProgressStateDto,
	PresetSummaryDto,
} from '../types';
import {
	countUnredactedSecrets,
	estimatePlanPayloadBytes,
	mergePresetWithDefaults,
	normalizeProfileSlug,
} from '../lib/planHelpers';
import { IdentityTab } from './builder/IdentityTab';
import { ScopeTab } from './builder/ScopeTab';
import { ModulesTab } from './builder/ModulesTab';
import { DatabaseTab } from './builder/DatabaseTab';
import { ConfigFinishTab } from './builder/ConfigFinishTab';
import { SummaryRail } from './builder/SummaryRail';

interface BuilderPanelProps {
	plan: ExportPlanDto;
	defaultPlan: ExportPlanDto;
	setPlan: React.Dispatch<React.SetStateAction<ExportPlanDto>>;
	audit: AuditReportDto;
	presets: PresetSummaryDto[];
	contributorFinishSteps: ContributorFinishStepDto[];
	csrf: CsrfTokenDto;
	chunkUrl: string;
	uploadUrl: string;
	downloadUrl: string;
	screenshotUrl: string;
	canRun: boolean;
	canDownload: boolean;
	isSuperuser: boolean;
	queueAvailable: boolean;
	busyAction: string | null;
	onSavePreset: (slug: string, label: string, description: string, plan: ExportPlanDto) => void;
	onQueueExport: (plan: ExportPlanDto) => void;
	onExportFinished: () => void;
}

export function BuilderPanel({
	plan,
	defaultPlan,
	setPlan,
	audit,
	presets,
	contributorFinishSteps,
	csrf,
	chunkUrl,
	uploadUrl,
	downloadUrl,
	screenshotUrl,
	canRun,
	canDownload,
	isSuperuser,
	queueAvailable,
	busyAction,
	onSavePreset,
	onQueueExport,
	onExportFinished,
}: BuilderPanelProps) {
	const { t } = useTranslations('ProcessReactExportProfile');
	const exportAbortRef = useRef<AbortController | null>(null);
	const uploadAbortRef = useRef<AbortController | null>(null);
	const [screenshotResetKey, setScreenshotResetKey] = useState(0);

	useEffect(() => {
		const runtime = getOptionalReactRuntime();
		void runtime?.ensureFieldsLoaded?.();
		void runtime?.ensureExtraFieldsLoaded?.();
		return () => {
			exportAbortRef.current?.abort();
			uploadAbortRef.current?.abort();
		};
	}, []);

	const [sectionTab, setSectionTab] = useState('identity');
	const [selectedPreset, setSelectedPreset] = useState(presets[0]?.slug || 'public-starter');
	const [savePresetSlug, setSavePresetSlug] = useState('');
	const [savePresetLabel, setSavePresetLabel] = useState('');
	const [showSavePresetForm, setShowSavePresetForm] = useState(false);

	useEffect(() => {
		if (presets.length > 0 && !presets.some((p) => p.slug === selectedPreset)) {
			setSelectedPreset(presets[0].slug);
		}
	}, [presets, selectedPreset]);

	const [screenshotPreview, setScreenshotPreview] = useState('');
	const [uploadingShot, setUploadingShot] = useState(false);
	const [uploadError, setUploadError] = useState('');

	const [jobState, setJobState] = useState<JobProgressStateDto | null>(null);
	const [isExporting, setIsExporting] = useState(false);
	const [exportError, setExportError] = useState('');

	const slugPreview = normalizeProfileSlug(plan.name) || 'starter-profile';
	const dirNamePreview = `site-${slugPreview}`;

	const estimatedPayload = useMemo(
		() => estimatePlanPayloadBytes(plan, audit),
		[plan.siteDirectories, plan.includedModules, plan.packagingMode, plan.moduleSourceOverrides, audit]
	);
	const exposedSecretsCount = useMemo(
		() => countUnredactedSecrets(plan, audit),
		[plan.scrubSecrets, plan.secretKeepAllowlist, audit.secrets]
	);
	const scrubbedSecretsCount = Math.max(0, audit.secrets.length - exposedSecretsCount);

	const handleApplyPreset = () => {
		const found = presets.find((p) => p.slug === selectedPreset);
		if (!found) {
			return;
		}
		setPlan(mergePresetWithDefaults(found.plan, defaultPlan));
	};

	const handleUploadScreenshot = async (file: File | null) => {
		if (!file || !canRun) {
			return;
		}
		uploadAbortRef.current?.abort();
		const abortController = new AbortController();
		uploadAbortRef.current = abortController;
		setUploadingShot(true);
		setUploadError('');
		const fallbackUploadError = t('builder.uploadFailed', 'Screenshot upload failed.');
		try {
			const safeUploadEndpoint = sanitizeSameOriginUrl(uploadUrl) || uploadUrl;
			const formData = new FormData();
			formData.append('screenshot', file);
			if (csrf?.value) {
				formData.append('_token', csrf.value);
			}
			const res = await fetch(safeUploadEndpoint, {
				method: 'POST',
				credentials: 'same-origin',
				signal: abortController.signal,
				headers: {
					'X-Requested-With': 'XMLHttpRequest',
					...(csrf?.value ? { 'X-CSRF-Token': csrf.value } : {}),
				},
				body: formData,
			});
			if (abortController.signal.aborted) {
				return;
			}
			type UploadScreenshotResponse = {
				ok?: boolean;
				filename?: string;
				previewUrl?: string;
				error?: string;
			};
			const rawText = await res.text();
			if (abortController.signal.aborted) {
				return;
			}
			let json: UploadScreenshotResponse | null = null;
			if (rawText.trim() !== '') {
				try {
					json = JSON.parse(rawText) as UploadScreenshotResponse;
				} catch {
					json = null;
				}
			}
			if (!res.ok || !json || !json.ok || !json.filename) {
				setUploadError(json?.error || fallbackUploadError);
				return;
			}
			setPlan((prev) => ({
				...prev,
				screenshotPath: json.filename || '',
				preserveExistingScreenshot: false,
			}));
			setScreenshotPreview(sanitizeSameOriginUrl(json.previewUrl || ''));
		} catch (err) {
			if (!abortController.signal.aborted) {
				setUploadError(err instanceof Error ? err.message : fallbackUploadError);
			}
		} finally {
			if (uploadAbortRef.current === abortController) {
				uploadAbortRef.current = null;
			}
			if (!abortController.signal.aborted) {
				setUploadingShot(false);
				setScreenshotResetKey((prev) => prev + 1);
			}
		}
	};

	const runChunkedExport = async () => {
		if (!canRun || isExporting) {
			return;
		}
		const abortController = new AbortController();
		exportAbortRef.current = abortController;
		setIsExporting(true);
		setExportError('');
		setJobState(null);

		const startFailedMsg = t('builder.chunkStartFailed', 'Failed to initialize export job.');
		const stepFailedMsg = t('builder.chunkStepFailed', 'Export step failed.');
		const exportFailedMsg = t('builder.chunkExportFailed', 'Export failed.');
		const executionFailedMsg = t('builder.chunkExecutionFailed', 'Export execution failed.');

		type ChunkJobResponse = {
			ok?: boolean;
			job?: JobProgressStateDto;
			error?: string;
		};

		try {
			const startRes = await fetchGatewayJson<ChunkJobResponse>(chunkUrl, {
				method: 'POST',
				payload: {
					op: 'start',
					plan,
				},
				csrfSource: csrf ? { csrf } : undefined,
				signal: abortController.signal,
			});
			if (abortController.signal.aborted) {
				return;
			}
			if (!startRes.ok || !startRes.data || !startRes.data.ok || !startRes.data.job) {
				throw new Error(startRes.data?.error || startRes.error || startFailedMsg);
			}

			let currentJob = startRes.data.job;
			setJobState(currentJob);

			let guard = 0;
			while (currentJob.status === 'running' && guard < 400) {
				if (abortController.signal.aborted) {
					return;
				}
				guard++;
				const stepRes = await fetchGatewayJson<ChunkJobResponse>(chunkUrl, {
					method: 'POST',
					payload: {
						op: 'step',
						jobId: currentJob.jobId,
					},
					csrfSource: csrf ? { csrf } : undefined,
					signal: abortController.signal,
				});
				if (abortController.signal.aborted) {
					return;
				}
				if (!stepRes.ok || !stepRes.data || !stepRes.data.ok || !stepRes.data.job) {
					throw new Error(stepRes.data?.error || stepRes.error || stepFailedMsg);
				}
				currentJob = stepRes.data.job;
				setJobState(currentJob);
			}

			if (currentJob.status !== 'completed') {
				throw new Error(
					currentJob.error ||
						(currentJob.status === 'running'
							? t('builder.chunkStepLimitExceeded', 'Export did not complete within the chunk step limit.')
							: exportFailedMsg)
				);
			}

			onExportFinished();
		} catch (err) {
			if (!abortController.signal.aborted) {
				setExportError(err instanceof Error ? err.message : executionFailedMsg);
			}
		} finally {
			if (exportAbortRef.current === abortController) {
				exportAbortRef.current = null;
			}
			if (!abortController.signal.aborted) {
				setIsExporting(false);
			}
		}
	};

	const safeScreenshotBase = sanitizeSameOriginUrl(screenshotUrl);
	const activePreviewUrl =
		sanitizeSameOriginUrl(screenshotPreview) ||
		(plan.preserveExistingScreenshot && plan.name && safeScreenshotBase !== ''
			? `${safeScreenshotBase}?profile=${encodeURIComponent(slugPreview)}`
			: '');

	const pipelineSteps = useMemo(
		() => [
			{ id: 'preflight', label: t('builder.stepPreflight', 'Pre-flight & Metadata') },
			{ id: 'config', label: t('builder.stepConfig', 'Config & Manifests') },
			{ id: 'database', label: t('builder.stepDatabase', 'Database & Secret Scrubbing') },
			{ id: 'files', label: t('builder.stepFiles', 'Site Files & Orphan Pruning') },
			{ id: 'finish', label: t('builder.stepFinish', 'Post-Install Script') },
			{ id: 'archive_verify', label: t('builder.stepArchiveVerify', 'Archive & Verification Doctor') },
		],
		[t]
	);

	return (
		<div className="min-w-0 space-y-6">
			{/* Top Preset Bar */}
			<Card>
				<CardContent className="flex flex-wrap items-end justify-between gap-3 p-4">
					<div className="flex min-w-0 flex-wrap items-end gap-2.5">
						<div className="flex min-w-0 flex-col gap-1">
							<Label htmlFor="rpe-preset-select">{t('builder.presetBarLabel', 'Load Preset Recipe')}</Label>
							<div className="w-full sm:w-72 max-w-full">
								<Fields.ComboboxFieldControl
									id="rpe-preset-select"
									name="rpe_preset_select"
									controlType="combobox"
									value={selectedPreset}
									clearable={false}
									onValueChange={(_name: string, nextValue: unknown) => {
										const str = String(nextValue ?? '');
										if (str !== '') {
											setSelectedPreset(str);
										}
									}}
									options={presets.map((p) => ({
										value: p.slug,
										label: p.label,
										description: p.builtIn
											? t('presets.builtInBadge', 'Built-in')
											: t('presets.customBadge', 'Saved JSON'),
										icon: p.builtIn ? 'bookmarks' : 'bookmark',
									}))}
								/>
							</div>
						</div>
						<Button variant="outline" size="md" icon="bookmarks" onClick={handleApplyPreset}>
							{t('builder.applyPreset', 'Apply Preset')}
						</Button>
					</div>

					{canRun && (
						<div className="flex items-center gap-2">
							<Button
								variant="outline"
								size="md"
								icon="bookmark"
								onClick={() => {
									setSavePresetSlug(slugPreview);
									setSavePresetLabel(plan.title || slugPreview);
									setShowSavePresetForm((prev) => !prev);
								}}
							>
								{t('builder.savePreset', 'Save as Preset')}
							</Button>
						</div>
					)}
				</CardContent>
				{showSavePresetForm && canRun && (
					<CardContent className="border-t border-border bg-muted/25 p-4">
						<div className="flex flex-wrap items-end gap-3">
							<div className="flex min-w-45 flex-1 flex-col gap-1">
								<Label htmlFor="rpe-save-preset-slug">{t('builder.presetNamePlaceholder', 'Preset slug (e.g. agency-starter)')}</Label>
								<Fields.SchemaField
									field={{
										id: 'rpe-save-preset-slug',
										name: 'rpe_save_preset_slug',
										type: 'slug',
										label: '',
										placeholder: t('builder.presetNamePlaceholder', 'Preset slug (e.g. agency-starter)'),
									}}
									value={savePresetSlug}
									suppressInlineSettings={true}
									onChange={(nextVal: unknown) => setSavePresetSlug(String(nextVal ?? ''))}
								/>
							</div>
							<div className="flex min-w-45 flex-1 flex-col gap-1">
								<Label htmlFor="rpe-save-preset-label">{t('builder.presetLabelPlaceholder', 'Display title')}</Label>
								<Input
									id="rpe-save-preset-label"
									value={savePresetLabel}
									onChange={(e: React.ChangeEvent<HTMLInputElement>) => setSavePresetLabel(e.target.value)}
									placeholder={t('builder.presetLabelPlaceholder', 'Display title')}
								/>
							</div>
							<Button
								variant="primary"
								icon="check"
								disabled={busyAction !== null || savePresetSlug.trim() === ''}
								onClick={() => {
									onSavePreset(savePresetSlug, savePresetLabel, plan.summary, plan);
									setShowSavePresetForm(false);
								}}
							>
								{t('builder.savePreset', 'Save as Preset')}
							</Button>
						</div>
					</CardContent>
				)}
			</Card>

			<div className="grid grid-cols-12 gap-6">
				{/* Left Main Workbench (8 cols) */}
				<div className="col-span-12 min-w-0 space-y-6 lg:col-span-8">
					<Tabs value={sectionTab} onValueChange={setSectionTab}>
						<TabsList className="flex h-auto w-full flex-wrap justify-start gap-1">
							<TabsTrigger value="identity" icon="photo">
								{t('builder.tabIdentity', '1. Identity')}
							</TabsTrigger>
							<TabsTrigger value="scope" icon="folder-code">
								{t('builder.tabScope', '2. Scope')}
							</TabsTrigger>
							<TabsTrigger value="modules" icon="package">
								{t('builder.tabModules', '3. Modules')}
							</TabsTrigger>
							<TabsTrigger value="database" icon="shield-lock" badge={audit.secrets.length > 0 ? audit.secrets.length : undefined}>
								{t('builder.tabDatabase', '4. Database')}
							</TabsTrigger>
							<TabsTrigger value="config" icon="file-code">
								{t('builder.tabConfig', '5. Config')}
							</TabsTrigger>
						</TabsList>

						<TabsContent value="identity">
							<IdentityTab
								plan={plan}
								setPlan={setPlan}
								audit={audit}
								dirNamePreview={dirNamePreview}
								screenshotPreview={screenshotPreview}
								setScreenshotPreview={setScreenshotPreview}
								uploadingShot={uploadingShot}
								uploadError={uploadError}
								activePreviewUrl={activePreviewUrl}
								canRun={canRun}
								screenshotResetKey={screenshotResetKey}
								onResetScreenshotControl={() => setScreenshotResetKey((prev) => prev + 1)}
								onUploadScreenshot={handleUploadScreenshot}
							/>
						</TabsContent>

						<TabsContent value="scope">
							<ScopeTab plan={plan} setPlan={setPlan} audit={audit} />
						</TabsContent>

						<TabsContent value="modules">
							<ModulesTab plan={plan} setPlan={setPlan} audit={audit} />
						</TabsContent>

						<TabsContent value="database">
							<DatabaseTab
								plan={plan}
								setPlan={setPlan}
								audit={audit}
								isSuperuser={isSuperuser}
								exposedSecretsCount={exposedSecretsCount}
								scrubbedSecretsCount={scrubbedSecretsCount}
							/>
						</TabsContent>

						<TabsContent value="config">
							<ConfigFinishTab
								plan={plan}
								setPlan={setPlan}
								audit={audit}
								contributorFinishSteps={contributorFinishSteps}
								isSuperuser={isSuperuser}
							/>
						</TabsContent>
					</Tabs>
				</div>

				{/* Right Sticky Summary & Execution Rail (4 cols) */}
				<div className="col-span-12 min-w-0 lg:col-span-4">
					<SummaryRail
						plan={plan}
						audit={audit}
						dirNamePreview={dirNamePreview}
						estimatedPayload={estimatedPayload}
						exposedSecretsCount={exposedSecretsCount}
						scrubbedSecretsCount={scrubbedSecretsCount}
						canRun={canRun}
						canDownload={canDownload}
						isSuperuser={isSuperuser}
						isExporting={isExporting}
						queueAvailable={queueAvailable}
						busyAction={busyAction}
						jobState={jobState}
						exportError={exportError}
						pipelineSteps={pipelineSteps}
						downloadUrl={downloadUrl}
						onStartExport={() => void runChunkedExport()}
						onQueueExport={onQueueExport}
					/>
				</div>
			</div>
		</div>
	);
}
