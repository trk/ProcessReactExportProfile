import type * as React from 'react';
import {
	Badge,
	Card,
	CardContent,
	CardHeader,
	CardTitle,
	Label,
	Separator,
	Switch,
	Table,
	TableBody,
	TableCell,
	TableHead,
	TableHeader,
	TableRow,
} from '@pw/react/ui';
import { Fields } from '@pw/react/fields';
import { useTranslations } from '@pw/react/hooks';
import type { AuditReportDto, ExportPlanDto } from '../../types';

interface ScopeTabProps {
	plan: ExportPlanDto;
	setPlan: React.Dispatch<React.SetStateAction<ExportPlanDto>>;
	audit: AuditReportDto;
}

export function ScopeTab({ plan, setPlan, audit }: ScopeTabProps) {
	const { t } = useTranslations('ProcessReactExportProfile');

	return (
		<Card>
			<CardHeader className="pb-3">
				<div className="flex flex-wrap items-center justify-between gap-2">
					<CardTitle>{t('builder.secScope', '2. Site Scope & Exclusions')}</CardTitle>
					<Badge variant="success" icon="sparkles">
						{t(
							'builder.devSavingsBadge',
							{
								size: audit.metrics.junkSavedFormatted,
								files: audit.metrics.junkSavedFiles,
							},
							'Dev Junk Excluded: -{size} ({files} items)'
						)}
					</Badge>
				</div>
			</CardHeader>
			<CardContent className="space-y-5">
				<Switch
					id="rpe-prune-orphans"
					checked={plan.pruneOrphanAssets}
					onCheckedChange={(checked: boolean) =>
						setPlan((prev) => ({ ...prev, pruneOrphanAssets: checked }))
					}
					label={t(
						'builder.pruneOrphansLabel',
						'Prune orphan asset directories (missing pages and unreferenced UUID media)'
					)}
				/>

				<Separator />

				<div className="space-y-2">
					<h3 className="text-xs font-semibold text-foreground">
						{t('builder.siteDirsHeading', 'Site Directories')}
					</h3>
					<Table>
						<TableHeader>
							<TableRow>
								<TableHead>{t('builder.colDirectory', 'Directory')}</TableHead>
								<TableHead className="text-right">{t('builder.colFiles', 'Files')}</TableHead>
								<TableHead className="text-right">{t('builder.colSize', 'Size')}</TableHead>
								<TableHead className="text-right">{t('builder.colInclude', 'Include')}</TableHead>
							</TableRow>
						</TableHeader>
						<TableBody>
							{audit.siteDirectories.map((dir) => {
								const checked = plan.siteDirectories[dir.path] ?? dir.defaultIncluded;
								return (
									<TableRow key={dir.path}>
										<TableCell>
											<div className="space-y-0.5">
												<div className="flex items-center gap-2">
													<span className="font-medium text-foreground">{dir.label}</span>
													<Badge variant="outline" mono>
														site/{dir.path}/
													</Badge>
												</div>
												<p className="text-[11px] text-muted-foreground">{dir.description}</p>
											</div>
										</TableCell>
										<TableCell className="text-right font-mono text-xs tabular-nums whitespace-nowrap">
											{dir.includedFiles}
										</TableCell>
										<TableCell className="text-right font-mono text-xs tabular-nums whitespace-nowrap">
											{dir.includedFormatted}
										</TableCell>
										<TableCell className="text-right">
											<div className="inline-flex justify-end">
												<Switch
													checked={checked}
													aria-label={t('builder.ariaIncludeDir', { path: dir.path }, 'Include site/{path}/')}
													onCheckedChange={(val: boolean) =>
														setPlan((prev) => ({
															...prev,
															siteDirectories: {
																...prev.siteDirectories,
																[dir.path]: val,
															},
														}))
													}
												/>
											</div>
										</TableCell>
									</TableRow>
								);
							})}
						</TableBody>
					</Table>
				</div>

				{audit.statusFiles.length > 0 && (
					<div className="space-y-2">
						<h3 className="text-xs font-semibold text-foreground">
							{t('builder.statusFilesHeading', 'Root Status & Bootstrap Files')}
						</h3>
						<div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
							{audit.statusFiles.map((file) => {
								const checked = plan.statusFiles[file.basename] ?? file.defaultIncluded;
								return (
									<div
										key={file.basename}
										className="flex items-center justify-between gap-2 rounded-md border border-border px-3 py-2"
									>
										<div className="min-w-0">
											<div className="font-mono text-xs text-foreground">site/{file.basename}</div>
											<div className="text-[11px] tabular-nums text-muted-foreground">{file.sizeFormatted}</div>
										</div>
										<Switch
											checked={checked}
											aria-label={t('builder.ariaIncludeFile', { file: file.basename }, 'Include {file}')}
											onCheckedChange={(val: boolean) =>
												setPlan((prev) => ({
													...prev,
													statusFiles: {
														...prev.statusFiles,
														[file.basename]: val,
													},
												}))
											}
										/>
									</div>
								);
							})}
						</div>
					</div>
				)}

				<div className="space-y-1.5">
					<Label htmlFor="rpe-custom-exclusions">
						{t('builder.customExclusionsLabel', 'Custom Glob Exclusions (relative to site/)')}
					</Label>
					<Fields.TagsFieldControl
						controlType="tags"
						id="rpe-custom-exclusions"
						name="customExclusions"
						inlinePortal
						value={plan.customExclusions}
						placeholder="templates/**/*.map"
						suggestions={[
							'templates/**/*.map',
							'templates/assets/*.map',
							'assets/ai/vectors.sqlite',
							'**/*.bak',
							'**/*.log',
							'templates/src/**',
						]}
						onValueChange={(_name: string, value: unknown) => {
							const list = Array.isArray(value)
								? value
										.map((item) => (typeof item === 'string' ? item.trim() : ''))
										.filter(Boolean)
								: [];
							setPlan((prev) => ({ ...prev, customExclusions: list }));
						}}
					/>
				</div>
			</CardContent>
		</Card>
	);
}
