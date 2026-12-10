import type * as React from 'react';
import { sanitizeSameOriginUrl, useEffect, useState } from '@pw/react/core';
import {
	Badge,
	Button,
	Card,
	CardContent,
	CardHeader,
	CardTitle,
	Input,
	Label,
	Separator,
	Textarea,
} from '@pw/react/ui';
import { Fields } from '@pw/react/fields';
import { useTranslations } from '@pw/react/hooks';
import type {
	AuditReportDto,
	ExportPlanDto,
	ExportTarget,
} from '../../types';

interface IdentityTabProps {
	plan: ExportPlanDto;
	setPlan: React.Dispatch<React.SetStateAction<ExportPlanDto>>;
	audit: AuditReportDto;
	dirNamePreview: string;
	screenshotPreview: string;
	setScreenshotPreview: React.Dispatch<React.SetStateAction<string>>;
	uploadingShot: boolean;
	uploadError: string;
	activePreviewUrl: string;
	canRun: boolean;
	screenshotResetKey: number;
	onResetScreenshotControl: () => void;
	onUploadScreenshot: (file: File | null) => Promise<void>;
}

export function IdentityTab({
	plan,
	setPlan,
	audit,
	dirNamePreview,
	screenshotPreview,
	setScreenshotPreview,
	uploadingShot,
	uploadError,
	activePreviewUrl,
	canRun,
	screenshotResetKey,
	onResetScreenshotControl,
	onUploadScreenshot,
}: IdentityTabProps) {
	const { t } = useTranslations('ProcessReactExportProfile');
	const safePreviewUrl = sanitizeSameOriginUrl(activePreviewUrl);
	const [erroredUrl, setErroredUrl] = useState<string | null>(null);

	useEffect(() => {
		setErroredUrl(null);
	}, [safePreviewUrl]);

	return (
		<Card>
			<CardHeader className="pb-3">
				<CardTitle>{t('builder.secIdentity', '1. Identity & Installer Preview')}</CardTitle>
			</CardHeader>
			<CardContent className="space-y-5">
				<div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
					<div className="space-y-1.5">
						<Label htmlFor="rpe-profile-name">{t('builder.fieldName', 'Profile Slug')}</Label>
						<Fields.SchemaField
							field={{
								id: 'rpe-profile-name',
								name: 'rpe_profile_name',
								type: 'slug',
								label: '',
							}}
							value={plan.name}
							suppressInlineSettings={true}
							onChange={(nextVal: unknown) =>
								setPlan((prev) => ({ ...prev, name: String(nextVal ?? '') }))
							}
						/>
						<p className="font-mono text-[11px] text-muted-foreground">
							{t('builder.fieldNameHint', { dir: dirNamePreview }, 'Output directory: {dir}')}
						</p>
					</div>

					<div className="space-y-1.5">
						<Label htmlFor="rpe-profile-title">{t('builder.fieldTitle', 'Profile Title')}</Label>
						<Input
							id="rpe-profile-title"
							value={plan.title}
							onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
								setPlan((prev) => ({ ...prev, title: e.target.value }))
							}
						/>
					</div>
				</div>

				<div className="space-y-1.5">
					<Label htmlFor="rpe-profile-summary">{t('builder.fieldSummary', 'Summary')}</Label>
					<Textarea
						id="rpe-profile-summary"
						rows={2}
						value={plan.summary}
						onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) =>
							setPlan((prev) => ({ ...prev, summary: e.target.value }))
						}
					/>
				</div>

				<div className="grid grid-cols-1 gap-4 sm:grid-cols-12">
					<div className="space-y-1.5 sm:col-span-3">
						<Label htmlFor="rpe-profile-version">{t('builder.fieldVersion', 'Version')}</Label>
						<Input
							id="rpe-profile-version"
							value={plan.version}
							onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
								setPlan((prev) => ({ ...prev, version: e.target.value }))
							}
						/>
					</div>

					<div className="space-y-1.5 sm:col-span-9">
						<span className="block text-xs font-medium leading-none text-foreground">
							{t('builder.fieldTarget', 'Output Target')}
						</span>
						<Fields.SegmentedFieldControl
							controlType="segmented"
							id="rpe-profile-target"
							name="target"
							label={t('builder.fieldTarget', 'Output Target')}
							inlinePortal
							fullWidth
							value={plan.target}
							onValueChange={(_name: string, value: unknown) => {
								if (typeof value === 'string' && value !== '') {
									setPlan((prev) => ({ ...prev, target: value as ExportTarget }));
								}
							}}
							options={[
								{
									value: 'both',
									label: t('builder.targetBoth', 'Dir + ZIP'),
									icon: 'package-export',
								},
								{
									value: 'directory',
									label: t('builder.targetDirectory', 'Directory'),
									icon: 'folder',
								},
								...(audit.environment.zipExtensionAvailable
									? [
											{
												value: 'zip',
												label: t('builder.targetZip', 'ZIP Only'),
												icon: 'file-zip',
											},
										]
									: []),
							]}
						/>
					</div>
				</div>

				<Separator />

				{/* Screenshot Upload + Live Installer Card Preview */}
				<div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
					<div className="space-y-2.5">
						<Label htmlFor="rpe-screenshot-file">{t('builder.screenshotLabel', 'Installer Screenshot (Optional)')}</Label>
						<p className="text-xs text-muted-foreground">
							{t('builder.screenshotHint', 'PNG, JPG, WEBP or GIF up to 5 MB. Recommended >= 760px wide.')}
						</p>
						<div
							aria-label={
								uploadingShot
									? t('builder.uploadingScreenshotBtn', 'Uploading...')
									: t('builder.uploadScreenshotBtn', 'Choose Screenshot')
							}
						>
							<Fields.ImageFieldControl
								key={screenshotResetKey}
								id="rpe-screenshot-file"
								name="rpe_screenshot_file"
								controlType="image"
								maxFiles={1}
								extensions={['png', 'jpg', 'jpeg', 'webp', 'gif']}
								disabled={!canRun || uploadingShot}
								onQueuedFilesChange={(files: File[]) => {
									const chosen = files[0] ?? null;
									if (chosen) {
										void onUploadScreenshot(chosen);
									}
								}}
							/>
						</div>
						<div className="flex items-center gap-2">
							{(plan.screenshotPath || screenshotPreview) && (
								<Button
									variant="ghost"
									size="sm"
									icon="trash"
									onClick={() => {
										setPlan((prev) => ({ ...prev, screenshotPath: '', preserveExistingScreenshot: false }));
										setScreenshotPreview('');
										setErroredUrl(null);
										onResetScreenshotControl();
									}}
								>
									{t('builder.clearScreenshot', 'Remove')}
								</Button>
							)}
						</div>
						{uploadError && (
							<p role="alert" className="text-xs text-destructive">
								{uploadError}
							</p>
						)}
					</div>

					<div className="rounded-lg border border-border bg-muted/20 p-3 space-y-2">
						<div className="flex flex-wrap items-center justify-between gap-2 text-xs">
							<span className="font-medium text-foreground">{plan.title || dirNamePreview}</span>
							<Badge variant="outline" mono>
								{dirNamePreview}
							</Badge>
						</div>
						<p className="text-[11px] text-muted-foreground line-clamp-2">
							{plan.summary || '—'}
						</p>
						{safePreviewUrl !== '' && erroredUrl !== safePreviewUrl ? (
							<div className="aspect-[16/10] max-h-48 w-full overflow-hidden rounded border border-border bg-muted/20">
								<img
									data-rpe-preview-img=""
									src={safePreviewUrl}
									alt={plan.title || dirNamePreview}
									onError={() => {
										setErroredUrl(safePreviewUrl);
									}}
									className="block size-full object-cover object-top"
								/>
							</div>
						) : (
							<div className="flex h-24 items-center justify-center rounded border border-dashed border-border text-[11px] text-muted-foreground">
								{t('profiles.noScreenshot', 'No installer screenshot attached')}
							</div>
						)}
					</div>
				</div>
			</CardContent>
		</Card>
	);
}
