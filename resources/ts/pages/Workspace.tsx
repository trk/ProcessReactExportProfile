import { router, useEffect, useState } from '@pw/react/core';
import { AppShell, type AppShellNavSection, type AppShellRecordHeaderProps } from '@pw/react/layout';
import { Button, ConfirmDialog } from '@pw/react/ui';
import { useKeyboardShortcuts, useTranslations } from '@pw/react/hooks';
import type { ExportPlanDto, WorkspaceProps } from '../types';
import { buildWorkspaceTabUrl, mergePresetWithDefaults } from '../lib/planHelpers';
import { ProfilesPanel } from '../panels/ProfilesPanel';
import { BuilderPanel } from '../panels/BuilderPanel';
import { PresetsPanel } from '../panels/PresetsPanel';

interface ConfirmState {
	open: boolean;
	action: string;
	slug: string;
	title: string;
	description: string;
	variant: 'primary' | 'warning' | 'danger';
	tab: string;
}

export function Workspace(props: WorkspaceProps) {
	const { t } = useTranslations('ProcessReactExportProfile');
	const [currentTab, setCurrentTab] = useState<'profiles' | 'builder' | 'presets'>(props.activeTab || 'profiles');
	const [busyAction, setBusyAction] = useState<string | null>(null);
	const [dismissedFeedback, setDismissedFeedback] = useState(false);
	const [plan, setPlan] = useState<ExportPlanDto>(() => props.defaultPlan);
	const [confirmState, setConfirmState] = useState<ConfirmState>({
		open: false,
		action: '',
		slug: '',
		title: '',
		description: '',
		variant: 'danger',
		tab: 'profiles',
	});

	useEffect(() => {
		if (props.activeTab) {
			setCurrentTab(props.activeTab);
		}
	}, [props.activeTab]);

	useEffect(() => {
		setDismissedFeedback(false);
	}, [props.feedback]);

	const handleNavigateTab = (nextTab: 'profiles' | 'builder' | 'presets') => {
		setCurrentTab(nextTab);
		try {
			const targetUrl = buildWorkspaceTabUrl(props.rootUrl, nextTab, window.location.search);
			window.history.replaceState(window.history.state, '', targetUrl);
		} catch {
			// Ignore history state updates in restricted frames
		}
	};

	const runAction = (action: string, payload: Record<string, unknown> = {}, targetTab?: 'profiles' | 'builder' | 'presets') => {
		setBusyAction(action);
		const csrfToken = props.csrf?.value || '';
		router.post(
			props.actionUrl,
			{
				action,
				tab: targetTab || currentTab,
				...(csrfToken ? { _token: csrfToken } : {}),
				...payload,
			} as NonNullable<Parameters<typeof router.post>[1]>,
			{
				preserveScroll: true,
				onFinish: () => {
					setBusyAction(null);
				},
			}
		);
	};

	const openConfirm = (cfg: Omit<ConfirmState, 'open'>) => {
		setConfirmState({ open: true, ...cfg });
	};

	const handleConfirmExecute = () => {
		const { action, slug, tab } = confirmState;
		setConfirmState((prev) => ({ ...prev, open: false }));
		runAction(action, { slug }, tab as 'profiles' | 'builder' | 'presets');
	};

	const handleLoadPlanIntoBuilder = (incomingPlan: ExportPlanDto) => {
		setPlan(mergePresetWithDefaults(incomingPlan, props.defaultPlan));
		handleNavigateTab('builder');
	};

	const handleRefreshAudit = () => {
		if (busyAction !== null) {
			return;
		}
		router.reload({
			data: { refresh: 1 },
			only: ['profiles', 'presets', 'audit', 'defaultPlan', 'contributorFinishSteps', 'csrf'],
		});
	};

	const shortcutsEnabled =
		props.workspace?.enableKeyboardShortcuts !== false &&
		busyAction === null &&
		!confirmState.open;

	useKeyboardShortcuts([
		{
			id: 'export-profile.refresh',
			keys: 'r',
			label: t('workspace.refreshAudit', 'Refresh Audit'),
			group: 'module',
			when: shortcutsEnabled,
			handler: handleRefreshAudit,
		},
	]);

	const verifiedCount = props.profiles.filter((p) => p.verificationStatus === 'verified').length;

	const tabItems = [
		{
			id: 'profiles',
			key: 'profiles',
			label: t('workspace.tabProfiles', 'Profiles Library'),
			description: t(
				'workspace.tabProfilesSubtitle',
				'Browse, inspect, verify, download, or refresh existing exported site profiles.'
			),
			icon: 'archive',
			badge: props.profiles.length > 0 ? props.profiles.length : null,
			badgeVariant: (verifiedCount > 0 ? 'success' : 'muted') as 'success' | 'muted',
			active: currentTab === 'profiles',
			onClick: () => handleNavigateTab('profiles'),
		},
		{
			id: 'builder',
			key: 'builder',
			label: t('workspace.tabBuilder', 'Workbench'),
			description: t(
				'workspace.tabBuilderSubtitle',
				'Configure profile identity, scope, module packaging, secret scrubbing, and post-install tasks.'
			),
			icon: 'package-export',
			badge: props.audit.metrics.secretCount > 0 ? props.audit.metrics.secretCount : null,
			badgeVariant: (props.audit.metrics.secretCount > 0 ? 'warning' : 'muted') as 'warning' | 'muted',
			active: currentTab === 'builder',
			onClick: () => handleNavigateTab('builder'),
		},
		{
			id: 'presets',
			key: 'presets',
			label: t('workspace.tabPresets', 'Presets & CLI'),
			description: t(
				'workspace.tabPresetsSubtitle',
				'Apply built-in or saved JSON presets and automate exports from the CLI.'
			),
			icon: 'bookmarks',
			badge: props.presets.length,
			badgeVariant: 'muted' as const,
			active: currentTab === 'presets',
			onClick: () => handleNavigateTab('presets'),
		},
	];

	const navSections: AppShellNavSection[] = [
		{
			id: 'export',
			label: t('workspace.sectionExport', 'Export'),
			items: [tabItems[0], tabItems[1]],
		},
		{
			id: 'automation',
			label: t('workspace.sectionAutomation', 'Automation'),
			items: [tabItems[2]],
		},
	];

	const mappedFeedback =
		!dismissedFeedback && props.feedback
			? {
					type: (props.feedback.ok ? 'success' : 'danger') as 'success' | 'danger',
					title: props.feedback.ok
						? t('feedback.completed', 'Operation Completed')
						: t('feedback.failed', 'Operation Failed'),
					message: props.feedback.message,
					output: props.feedback.details || undefined,
					timestamp: props.feedback.timestamp,
				}
			: null;

	const currentMeta = tabItems.find((item) => item.key === currentTab) || tabItems[0];

	const recordHeader: AppShellRecordHeaderProps = {
		title: currentMeta.label,
		subtitle: currentMeta.description,
		showHeadButtonsPortal: false,
		actions: (
			<div className="flex flex-wrap items-center gap-2">
				<Button
					variant="outline"
					size="sm"
					icon="refresh"
					disabled={busyAction !== null}
					onClick={handleRefreshAudit}
				>
					{t('workspace.refreshAudit', 'Refresh Audit')}
				</Button>
				{currentTab !== 'builder' &&
				props.canRun &&
				!(currentTab === 'profiles' && props.profiles.length === 0) ? (
					<Button
						variant="primary"
						size="sm"
						icon="package-export"
						onClick={() => handleNavigateTab('builder')}
					>
						{t('profiles.startFirstExport', 'Open Export Workbench')}
					</Button>
				) : null}
			</div>
		),
	};

	return (
		<AppShell
			workspace={props.workspace}
			title={t('workspace.title', 'Export Site Profile')}
			subtitle={t(
				'workspace.subtitle',
				'Audit your site, scrub credentials, package distributable profiles, and verify installer readiness.'
			)}
			icon="package-export"
			pills={[
				...(props.isDemoMode
					? [
							{
								label: t('workspace.demoPill', 'Demo Mode'),
								variant: 'warning' as const,
							},
						]
					: []),
				{
					label: `${props.audit.environment.dbEngine} · ${props.audit.environment.dbCharset}`,
					variant: 'outline',
				},
				{
					label: `PW ${props.audit.environment.processwireVersion}`,
					variant: 'outline',
				},
			]}
			sections={navSections}
			activeNav={currentTab}
			feedback={mappedFeedback}
			onDismissFeedback={() => setDismissedFeedback(true)}
			recordHeader={recordHeader}
		>
			<div data-rpe-workspace="">
				{currentTab === 'profiles' && (
					<ProfilesPanel
						profiles={props.profiles}
						presetsCount={props.presets.length}
						downloadUrl={props.downloadUrl}
						screenshotUrl={props.screenshotUrl}
						canRun={props.canRun}
						canDownload={props.canDownload}
						canDelete={props.canDelete}
						isSuperuser={props.isSuperuser}
						busyAction={busyAction}
						onOpenWorkbench={() => handleNavigateTab('builder')}
						onEditInBuilder={handleLoadPlanIntoBuilder}
						onVerify={(slug) => runAction('verify_profile', { slug }, 'profiles')}
						onConfirmUpdate={(slug) =>
							openConfirm({
								action: 'quick_update',
								slug,
								variant: 'primary',
								tab: 'profiles',
								title: t('profiles.updateConfirmTitle', { name: slug }, 'Re-export Profile "{name}"'),
								description: t(
									'profiles.updateConfirmDesc',
									{ name: slug },
									'Rebuild site-{name} using its stored export plan and latest database/asset state.'
								),
							})
						}
						onConfirmDelete={(slug) =>
							openConfirm({
								action: 'delete_profile',
								slug,
								variant: 'danger',
								tab: 'profiles',
								title: t('profiles.deleteConfirmTitle', { name: slug }, 'Delete Exported Profile "{name}"'),
								description: t(
									'profiles.deleteConfirmDesc',
									{ name: slug },
									'Permanently remove the directory, ZIP archive, and metadata files for site-{name}.'
								),
							})
						}
					/>
				)}

				{currentTab === 'builder' && (
					<BuilderPanel
						plan={plan}
						defaultPlan={props.defaultPlan}
						setPlan={setPlan}
						audit={props.audit}
						presets={props.presets}
						contributorFinishSteps={props.contributorFinishSteps}
						csrf={props.csrf}
						chunkUrl={props.chunkUrl}
						uploadUrl={props.uploadUrl}
						downloadUrl={props.downloadUrl}
						screenshotUrl={props.screenshotUrl}
						canRun={props.canRun}
						canDownload={props.canDownload}
						isSuperuser={props.isSuperuser}
						queueAvailable={props.queueAvailable}
						busyAction={busyAction}
						onSavePreset={(presetSlug, presetLabel, presetDescription, targetPlan) =>
							runAction(
								'save_preset',
								{
									preset_slug: presetSlug,
									preset_label: presetLabel,
									preset_description: presetDescription,
									plan: targetPlan,
								},
								'presets'
							)
						}
						onQueueExport={(targetPlan) =>
							runAction('queue_export', { plan: targetPlan }, 'builder')
						}
						onExportFinished={handleRefreshAudit}
					/>
				)}

				{currentTab === 'presets' && (
					<PresetsPanel
						presets={props.presets}
						canRun={props.canRun}
						busyAction={busyAction}
						onLoadPreset={handleLoadPlanIntoBuilder}
						onConfirmDelete={(slug) =>
							openConfirm({
								action: 'delete_preset',
								slug,
								variant: 'danger',
								tab: 'presets',
								title: t('presets.deleteConfirmTitle', { name: slug }, 'Delete Preset "{name}"'),
								description: t(
									'presets.deleteConfirmDesc',
									{ name: slug },
									'Remove site/profiles/{name}.json from disk.'
								),
							})
						}
					/>
				)}
			</div>

			<ConfirmDialog
				open={confirmState.open}
				onOpenChange={(open: boolean) => setConfirmState((prev) => ({ ...prev, open }))}
				title={confirmState.title}
				description={confirmState.description}
				variant={confirmState.variant}
				confirmLabel={t('workspace.confirmLabel', 'Confirm')}
				loading={busyAction !== null}
				onConfirm={handleConfirmExecute}
			/>
		</AppShell>
	);
}
