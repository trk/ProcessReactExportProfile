import type * as React from 'react';
import {
	Card,
	CardContent,
	CardHeader,
	CardTitle,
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
import type { AuditReportDto, ContributorFinishStepDto, ExportPlanDto } from '../../types';

interface ConfigFinishTabProps {
	plan: ExportPlanDto;
	setPlan: React.Dispatch<React.SetStateAction<ExportPlanDto>>;
	audit: AuditReportDto;
	contributorFinishSteps: ContributorFinishStepDto[];
	isSuperuser: boolean;
}

export function ConfigFinishTab({
	plan,
	setPlan,
	audit,
	contributorFinishSteps,
	isSuperuser,
}: ConfigFinishTabProps) {
	const { t } = useTranslations('ProcessReactExportProfile');

	return (
		<Card>
			<CardHeader className="pb-3">
				<CardTitle>{t('builder.secConfigFinish', '5. Config Diff & finish.php')}</CardTitle>
			</CardHeader>
			<CardContent className="space-y-5">
				<div className="space-y-2">
					<h3 className="text-xs font-semibold text-foreground">
						{t('builder.configDiffsHeading', 'Unique site/config.php Properties')}
					</h3>
					{audit.configDiffs.length === 0 ? (
						<p className="rounded-md border border-border bg-muted/20 p-3 text-xs text-muted-foreground">
							{t('builder.configDiffsEmpty', 'No custom differences detected between site/config.php and wire/config.php.')}
						</p>
					) : (
						<Table>
							<TableHeader>
								<TableRow>
									<TableHead>{t('builder.colProperty', 'Property')}</TableHead>
									<TableHead>{t('builder.colValue', 'Value')}</TableHead>
									<TableHead className="text-right">{t('builder.colExport', 'Export')}</TableHead>
								</TableRow>
							</TableHeader>
							<TableBody>
								{audit.configDiffs.map((diff) => {
									const included = plan.configProperties.includes(diff.property);
									return (
										<TableRow key={diff.property}>
											<TableCell className="font-mono text-xs text-foreground">
												$config-&gt;{diff.property}
											</TableCell>
											<TableCell className="max-w-xs truncate font-mono text-[11px] text-muted-foreground">
												{diff.sensitive ? (
													<span className="inline-flex items-center gap-1.5">
														<span className="rounded bg-warning/15 px-1.5 py-0.5 font-sans text-[10px] font-medium text-warning">
															{t('builder.sensitiveMaskedBadge', 'Masked')}
														</span>
														<span>{diff.preview}</span>
													</span>
												) : (
													diff.preview
												)}
											</TableCell>
											<TableCell className="text-right">
												<div className="inline-flex justify-end">
													<Switch
														checked={included}
														aria-label={t('builder.ariaIncludeConfig', { property: diff.property }, 'Include $config->{property}')}
														onCheckedChange={(val: boolean) =>
															setPlan((prev) => {
																const next = new Set(prev.configProperties);
																if (val) {
																	next.add(diff.property);
																} else {
																	next.delete(diff.property);
																}
																return { ...prev, configProperties: Array.from(next) };
															})
														}
													/>
												</div>
											</TableCell>
										</TableRow>
									);
								})}
							</TableBody>
						</Table>
					)}
				</div>

				<Separator />

				<div className="space-y-2.5">
					<h3 className="text-xs font-semibold text-foreground">
						{t('builder.finishTasksHeading', 'Post-Install finish.php Tasks')}
					</h3>
					<div className="space-y-2">
						{[
							{ id: 'refresh_modules', label: t('builder.taskRefreshModules', 'Refresh ProcessWire module cache on install') },
							{ id: 'clear_caches', label: t('builder.taskClearCaches', 'Clear exported WireCache entries on install') },
							...contributorFinishSteps.map((s) => ({ id: s.id, label: s.label })),
						].map((task) => {
							const enabled = plan.finishTasks.includes(task.id);
							return (
								<div
									key={task.id}
									className="flex items-center justify-between gap-2 rounded-md border border-border px-3 py-2"
								>
									<span className="text-xs text-foreground">{task.label}</span>
									<Switch
										checked={enabled}
										aria-label={task.label}
										onCheckedChange={(val: boolean) =>
											setPlan((prev) => {
												const next = new Set(prev.finishTasks);
												if (val) {
													next.add(task.id);
												} else {
													next.delete(task.id);
												}
												return { ...prev, finishTasks: Array.from(next) };
											})
										}
									/>
								</div>
							);
						})}
					</div>
				</div>

				{isSuperuser && (
					<Fields.SchemaField
						field={{
							id: 'rpe-custom-finish-php',
							name: 'custom_finish_php',
							type: 'textarea',
							editorMode: 'code',
							codeLanguage: 'php',
							monospace: true,
							rows: 4,
							placeholder: "// $wire->log->save('install', 'Profile setup finished');",
							label: t('builder.customFinishPhpLabel', 'Custom PHP Post-Install Snippet (Superuser only)'),
						}}
						inlinePortal
						value={plan.customFinishPhp}
						onChange={(nextVal) =>
							setPlan((prev) => ({ ...prev, customFinishPhp: typeof nextVal === 'string' ? nextVal : '' }))
						}
					/>
				)}
			</CardContent>
		</Card>
	);
}
