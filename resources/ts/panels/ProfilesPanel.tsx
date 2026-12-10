import { DynamicIcon, sanitizeSameOriginUrl, useState } from '@pw/react/core';
import {
	Alert,
	AlertDescription,
	Badge,
	Button,
	Card,
	CardContent,
	CardDescription,
	CardHeader,
	CardTitle,
	CopyValueButton,
	DropdownMenu,
	type DropdownMenuItem,
	EmptyState,
	Separator,
	Sheet,
	StatCard,
	Table,
	TableBody,
	TableCell,
	TableHead,
	TableHeader,
	TableRow,
} from '@pw/react/ui';
import { useTranslations } from '@pw/react/hooks';
import type { ExportPlanDto, ProfileSummaryDto } from '../types';
import { formatBytes } from '../lib/planHelpers';

interface ProfilesPanelProps {
	profiles: ProfileSummaryDto[];
	presetsCount: number;
	downloadUrl: string;
	screenshotUrl: string;
	canRun: boolean;
	canDownload: boolean;
	canDelete: boolean;
	isSuperuser: boolean;
	busyAction: string | null;
	onOpenWorkbench: () => void;
	onEditInBuilder: (plan: ExportPlanDto) => void;
	onVerify: (slug: string) => void;
	onConfirmUpdate: (slug: string) => void;
	onConfirmDelete: (slug: string) => void;
}

export function ProfilesPanel({
	profiles,
	presetsCount,
	downloadUrl,
	screenshotUrl,
	canRun,
	canDownload,
	canDelete,
	isSuperuser,
	busyAction,
	onOpenWorkbench,
	onEditInBuilder,
	onVerify,
	onConfirmUpdate,
	onConfirmDelete,
}: ProfilesPanelProps) {
	const { t } = useTranslations('ProcessReactExportProfile');
	const [previewSlug, setPreviewSlug] = useState<string | null>(null);

	const safeDownloadBase = sanitizeSameOriginUrl(downloadUrl);
	const safeScreenshotBase = sanitizeSameOriginUrl(screenshotUrl);
	const totalBytes = profiles.reduce((acc, item) => acc + item.totalBytes, 0);
	const verifiedCount = profiles.filter((p) => p.verificationStatus === 'verified').length;
	const activePreview = previewSlug ? profiles.find((p) => p.slug === previewSlug) || null : null;
	const activeScreenshotUrl =
		activePreview && activePreview.hasScreenshot && safeScreenshotBase !== ''
			? sanitizeSameOriginUrl(`${safeScreenshotBase}?profile=${encodeURIComponent(activePreview.slug)}&v=${activePreview.updatedTimestamp}`)
			: '';

	const renderStatusBadge = (status: ProfileSummaryDto['verificationStatus']) => {
		if (status === 'verified') {
			return (
				<Badge variant="success" dot>
					{t('profiles.badgeVerified', 'Verified')}
				</Badge>
			);
		}
		if (status === 'warnings') {
			return (
				<Badge variant="warning" dot>
					{t('profiles.badgeWarnings', 'Warnings')}
				</Badge>
			);
		}
		if (status === 'failed') {
			return (
				<Badge variant="danger" dot>
					{t('profiles.badgeFailed', 'Failed')}
				</Badge>
			);
		}
		return (
			<Badge variant="muted" dot>
				{t('profiles.badgeUnverified', 'Unverified')}
			</Badge>
		);
	};

	return (
		<div className="space-y-6">
			<div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
				<StatCard
					label={t('profiles.totalProfiles', 'Exported Profiles')}
					value={profiles.length}
					icon="archive"
					tone="primary"
				/>
				<StatCard
					label={t('profiles.totalFootprint', 'Storage Footprint')}
					value={formatBytes(totalBytes)}
					icon="database"
					tone="muted"
				/>
				<StatCard
					label={t('profiles.verifiedCount', 'Verified Clean')}
					value={`${verifiedCount} / ${profiles.length}`}
					icon="shield-check"
					tone={verifiedCount > 0 ? 'success' : 'muted'}
				/>
				<StatCard
					label={t('profiles.activePresets', 'Saved Presets')}
					value={presetsCount}
					icon="bookmarks"
					tone="muted"
				/>
			</div>

			{!canRun && (
				<Alert variant="warning">
					<DynamicIcon name="lock" className="size-4" />
					<AlertDescription>
						{t('workspace.readOnlyNotice', 'Read-only access: profile exports, downloads, and deletions are restricted.')}
					</AlertDescription>
				</Alert>
			)}

			{profiles.length === 0 ? (
				<EmptyState
					icon="package-export"
					title={t('profiles.emptyTitle', 'No Exported Profiles Yet')}
					description={t(
						'profiles.emptyDescription',
						'Launch the Export Workbench to audit your site, scrub secrets, and create an installable ProcessWire profile.'
					)}
					action={
						canRun ? (
							<Button icon="package-export" onClick={onOpenWorkbench}>
								{t('profiles.startFirstExport', 'Open Export Workbench')}
							</Button>
						) : undefined
					}
				/>
			) : (
				<Card>
					<CardHeader className="pb-3">
						<CardTitle>{t('profiles.tableHeading', 'Exported Site Profiles')}</CardTitle>
						<CardDescription>
							{t(
								'profiles.tableDescription',
								'Stored under site/assets/backups/export-profile/ with SHA-256 checksums and verification manifests.'
							)}
						</CardDescription>
					</CardHeader>
					<CardContent className="p-0">
						<Table>
							<TableHeader>
								<TableRow>
									<TableHead>{t('profiles.colProfile', 'Profile')}</TableHead>
									<TableHead>{t('profiles.colArtifacts', 'Outputs')}</TableHead>
									<TableHead className="text-right">{t('profiles.colSize', 'Size')}</TableHead>
									<TableHead>{t('profiles.colStatus', 'Verification')}</TableHead>
									<TableHead>{t('profiles.colUpdated', 'Updated')}</TableHead>
									<TableHead className="text-right">{t('profiles.colActions', 'Actions')}</TableHead>
								</TableRow>
							</TableHeader>
							<TableBody>
								{profiles.map((profile) => {
									const requiresSuperForDownload =
										(profile.containsUsers || profile.containsUnredactedSecrets || profile.hasManifest === false) && !isSuperuser;
									const compactUpdated = profile.updatedAt
										? profile.updatedAt.slice(0, 10)
										: '—';
									const actionMenuItems: DropdownMenuItem[] = [
										{
											key: 'preview',
											label: t('profiles.previewInstaller', 'Installer Preview'),
											icon: 'eye',
											onSelect: () => setPreviewSlug(profile.slug),
										},
										...(canRun
											? [
													{
														key: 'verify',
														label: t('profiles.verifyProfile', 'Verify'),
														icon: 'shield-check',
														disabled: busyAction !== null,
														onSelect: () => onVerify(profile.slug),
													},
												]
											: []),
										...(canRun && profile.canQuickUpdate
											? [
													{
														key: 'quick-update',
														label: t('profiles.updateProfile', 'Quick Update'),
														icon: 'refresh',
														disabled: busyAction !== null,
														onSelect: () => onConfirmUpdate(profile.slug),
													},
												]
											: []),
										...(canRun && profile.plan
											? [
													{
														key: 'edit-workbench',
														label: t('profiles.loadIntoBuilder', 'Edit in Workbench'),
														icon: 'adjustments',
														onSelect: () => {
															if (profile.plan) {
																onEditInBuilder(profile.plan);
															}
														},
													},
												]
											: []),
										...(canDelete
											? [
													{
														key: 'delete',
														label: t('profiles.deleteProfile', 'Delete'),
														icon: 'trash',
														variant: 'danger' as const,
														separatorBefore: true,
														disabled: busyAction !== null,
														onSelect: () => onConfirmDelete(profile.slug),
													},
												]
											: []),
									];

									return (
										<TableRow key={profile.slug}>
											<TableCell>
												<div className="min-w-[180px] max-w-[270px] 2xl:max-w-[360px] space-y-1">
													<div className="flex flex-wrap items-center gap-1.5">
														<span
															className="max-w-full truncate font-medium text-foreground"
															title={profile.title}
														>
															{profile.title}
														</span>
														<Badge variant="outline" mono>
															{profile.dirName}
														</Badge>
														<Badge variant="secondary">
															{profile.packagingMode === 'full'
																? t('profiles.badgeFull', 'Full Source')
																: t('profiles.badgeSlim', 'Slim')}
														</Badge>
														{profile.containsUsers && (
															<Badge variant="warning" icon="shield-lock">
																{t('profiles.badgeUsersIncluded', 'Contains Users')}
															</Badge>
														)}
														{profile.containsUnredactedSecrets && (
															<Badge variant="danger" icon="alert-triangle">
																{t('profiles.badgeSecretsKept', 'Secrets Unscrubbed')}
															</Badge>
														)}
													</div>
													{profile.summary && (
														<p
															className="truncate text-xs text-muted-foreground"
															title={profile.summary}
														>
															{profile.summary}
														</p>
													)}
												</div>
											</TableCell>
											<TableCell className="whitespace-nowrap">
												<div className="inline-flex flex-nowrap items-center gap-1">
													{profile.hasDirectory && (
														<Badge variant="outline" icon="folder">
															DIR
														</Badge>
													)}
													{profile.hasZip && (
														<Badge variant="outline" icon="file-zip">
															ZIP
														</Badge>
													)}
												</div>
											</TableCell>
											<TableCell className="text-right font-mono text-xs tabular-nums whitespace-nowrap">
												{profile.totalFormatted}
											</TableCell>
											<TableCell className="whitespace-nowrap">{renderStatusBadge(profile.verificationStatus)}</TableCell>
											<TableCell
												className="text-xs tabular-nums text-muted-foreground whitespace-nowrap"
												title={profile.updatedAt || undefined}
											>
												{compactUpdated}
											</TableCell>
											<TableCell className="text-right whitespace-nowrap">
												<div className="inline-flex flex-nowrap items-center justify-end gap-1.5">
													<Button
														variant="outline"
														size="sm"
														icon="eye"
														aria-label={`${t('profiles.previewInstaller', 'Installer Preview')} ${profile.dirName}`}
														title={t('profiles.previewInstaller', 'Installer Preview')}
														onClick={() => setPreviewSlug(profile.slug)}
													/>
													{canDownload && profile.hasZip && !requiresSuperForDownload && safeDownloadBase !== '' && (
														<Button variant="primary" size="sm" icon="download" asChild>
															<a
																href={`${safeDownloadBase}?profile=${encodeURIComponent(profile.slug)}`}
																aria-label={`${t('profiles.downloadZip', 'Download ZIP')} ${profile.dirName}`}
																title={t('profiles.downloadZip', 'Download ZIP')}
															>
																ZIP
															</a>
														</Button>
													)}
													<DropdownMenu
														align="end"
														triggerIcon="more-horizontal"
														triggerAriaLabel={`${t('profiles.colActions', 'Actions')} ${profile.dirName}`}
														items={actionMenuItems}
													/>
												</div>
											</TableCell>
										</TableRow>
									);
								})}
							</TableBody>
						</Table>
					</CardContent>
				</Card>
			)}

			<Sheet
				open={Boolean(activePreview)}
				onOpenChange={(open: boolean) => {
					if (!open) {
						setPreviewSlug(null);
					}
				}}
				title={activePreview?.title || t('profiles.sheetTitle', 'Installer & Verification Preview')}
				subtitle={activePreview?.dirName || t('profiles.sheetSubtitle', 'ProcessWire 3.x Installer Card & SHA-256 Digest')}
			>
				{activePreview && (
					<div className="space-y-6">
						<div className="space-y-2">
							<h3 className="text-xs font-semibold text-foreground">
								{t('profiles.installerPreviewCardTitle', 'How This Profile Appears During ProcessWire Installation')}
							</h3>
							<div className="rounded-lg border border-border bg-muted/25 p-4 space-y-3">
								<div className="flex items-center justify-between gap-2">
									<div className="rounded-md border border-input bg-background px-3 py-1.5 text-sm font-medium text-foreground">
										{activePreview.title}
									</div>
									<Badge variant="outline" mono>
										v{activePreview.version}
									</Badge>
								</div>
								<p className="text-xs leading-relaxed text-muted-foreground">
									{activePreview.summary || '—'}
								</p>
								{activeScreenshotUrl !== '' ? (
									<div className="aspect-[16/10] max-h-64 w-full overflow-hidden rounded-md border border-border bg-muted/20">
										<img
											data-rpe-preview-img=""
											src={activeScreenshotUrl}
											alt={activePreview.title}
											className="block size-full object-cover object-top"
										/>
									</div>
								) : (
									<div className="flex h-28 items-center justify-center rounded-md border border-dashed border-border text-xs text-muted-foreground">
										{t('profiles.noScreenshot', 'No installer screenshot attached')}
									</div>
								)}
							</div>
						</div>

						{activePreview.verification && (
							<div className="space-y-2">
								<div className="flex flex-wrap items-center justify-between gap-2">
									<h3 className="text-xs font-semibold text-foreground">
										{t('profiles.colStatus', 'Verification')}
									</h3>
									{renderStatusBadge(activePreview.verificationStatus)}
								</div>
								<div className="divide-y divide-border rounded-md border border-border">
									{activePreview.verification.checks.map((check) => (
										<div key={check.id} className="flex items-start gap-2.5 p-3 text-xs">
											<DynamicIcon
												name={check.passed ? 'check' : 'alert-triangle'}
												className={
													check.passed
														? 'mt-0.5 size-3.5 shrink-0 text-success'
														: 'mt-0.5 size-3.5 shrink-0 text-destructive'
												}
											/>
											<div className="min-w-0 flex-1 space-y-0.5">
												<div className="font-medium text-foreground">{check.label}</div>
												<div className="text-muted-foreground">{check.detail}</div>
											</div>
										</div>
									))}
								</div>
							</div>
						)}

						{Object.keys(activePreview.checksums || {}).length > 0 && (
							<div className="space-y-2">
								<h3 className="text-xs font-semibold text-foreground">
									{t('profiles.checksumsHeading', 'SHA-256 Integrity Checksums')}
								</h3>
								<div className="divide-y divide-border rounded-md border border-border">
									{Object.entries(activePreview.checksums).map(([artifact, digest]) => (
										<div key={artifact} className="flex items-center justify-between gap-2 px-3 py-2 text-xs">
											<span className="truncate font-mono text-foreground">{artifact}</span>
											<div className="flex items-center gap-1.5">
												<span className="font-mono text-[11px] text-muted-foreground">
													{digest.slice(0, 12)}…{digest.slice(-8)}
												</span>
												<CopyValueButton value={digest} subjectLabel={`SHA-256 (${artifact})`} revealOnHover={false} />
											</div>
										</div>
									))}
								</div>
							</div>
						)}

						{activePreview.plan && canRun && (
							<>
								<Separator />
								<div className="flex justify-end">
									<Button
										variant="outline"
										icon="adjustments"
										onClick={() => {
											const targetPlan = activePreview.plan;
											setPreviewSlug(null);
											if (targetPlan) {
												onEditInBuilder(targetPlan);
											}
										}}
									>
										{t('profiles.loadIntoBuilder', 'Edit in Workbench')}
									</Button>
								</div>
							</>
						)}
					</div>
				)}
			</Sheet>
		</div>
	);
}
