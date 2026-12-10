import type * as React from 'react';
import {
	Badge,
	Card,
	CardContent,
	CardHeader,
	CardTitle,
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
import type { AuditReportDto, ExportPlanDto, PackagingMode } from '../../types';
import { formatBytes } from '../../lib/planHelpers';

interface ModulesTabProps {
	plan: ExportPlanDto;
	setPlan: React.Dispatch<React.SetStateAction<ExportPlanDto>>;
	audit: AuditReportDto;
}

export function ModulesTab({ plan, setPlan, audit }: ModulesTabProps) {
	const { t } = useTranslations('ProcessReactExportProfile');

	return (
		<Card>
			<CardHeader className="pb-3">
				<CardTitle>{t('builder.secModules', '3. Modules & Packaging')}</CardTitle>
			</CardHeader>
			<CardContent className="space-y-4">
				<div className="space-y-3 rounded-md border border-border bg-muted/20 p-3.5">
					<Switch
						id="rpe-packaging-slim"
						checked={plan.packagingMode === 'slim'}
						onCheckedChange={(checked: boolean) =>
							setPlan((prev) => ({ ...prev, packagingMode: checked ? 'slim' : 'full' }))
						}
						label={t(
							'builder.packagingModeLabel',
							'Production Slim Packaging (omit tests, uncompiled TS/CSS, and dev configs; preserve vendor/ & dist/)'
						)}
					/>
					<Switch
						id="rpe-config-dev-example"
						checked={plan.includeConfigDevExample}
						onCheckedChange={(checked: boolean) =>
							setPlan((prev) => ({ ...prev, includeConfigDevExample: checked }))
						}
						label={t('builder.includeConfigDevExample', 'Generate clean config-dev.php.example template')}
					/>
					<Switch
						id="rpe-composer-manifest"
						checked={plan.includeComposerManifest}
						onCheckedChange={(checked: boolean) =>
							setPlan((prev) => ({ ...prev, includeComposerManifest: checked }))
						}
						label={t('builder.includeComposerManifest', 'Generate composer-requirements.json dependency summary')}
					/>
				</div>

				<h3 className="text-xs font-semibold text-foreground">
					{t('builder.modulesHeading', 'Installed & Site Modules')}
				</h3>
				<Table>
					<TableHeader>
						<TableRow>
							<TableHead>{t('builder.colModule', 'Module')}</TableHead>
							<TableHead>{t('builder.colMode', 'Mode')}</TableHead>
							<TableHead className="text-right">{t('builder.colSize', 'Size')}</TableHead>
							<TableHead className="text-right">{t('builder.colInclude', 'Include')}</TableHead>
						</TableRow>
					</TableHeader>
					<TableBody>
						{audit.modules.map((mod) => {
							const included = plan.includedModules[mod.dir] ?? mod.defaultIncluded;
							const mode = plan.moduleSourceOverrides[mod.dir] ?? plan.packagingMode;
							return (
								<TableRow key={mod.dir}>
									<TableCell>
										<div className="space-y-0.5">
											<div className="flex flex-wrap items-center gap-1.5">
												<span className="font-medium text-foreground">{mod.dir}</span>
												{mod.hasDist && <Badge variant="outline">dist</Badge>}
												{mod.hasVendor && <Badge variant="outline">vendor</Badge>}
												{!mod.installed && (
													<Badge variant="muted">{t('builder.badgeUninstalled', 'Uninstalled')}</Badge>
												)}
											</div>
											{mod.excludeReason && (
												<p className="text-[11px] text-muted-foreground">{mod.excludeReason}</p>
											)}
										</div>
									</TableCell>
									<TableCell className="whitespace-nowrap">
										<div className="inline-flex min-w-max">
											<Fields.SegmentedFieldControl
												controlType="segmented"
												id={`rpe-module-mode-${mod.dir}`}
												name={`module_mode_${mod.dir}`}
												label={t('builder.ariaModuleMode', { module: mod.dir }, 'Source mode for {module}')}
												inlinePortal
												value={mode}
												onValueChange={(_name: string, value: unknown) => {
													if (typeof value === 'string' && value !== '') {
														setPlan((prev) => ({
															...prev,
															moduleSourceOverrides: {
																...prev.moduleSourceOverrides,
																[mod.dir]: value as PackagingMode,
															},
														}));
													}
												}}
												options={[
													{ value: 'slim', label: t('builder.moduleSlim', 'Slim') },
													{ value: 'full', label: t('builder.moduleFull', 'Full') },
												]}
											/>
										</div>
									</TableCell>
									<TableCell className="text-right font-mono text-xs tabular-nums whitespace-nowrap">
										{mode === 'full' ? formatBytes(mod.slimBytes + mod.skippedBytes) : mod.slimFormatted}
									</TableCell>
									<TableCell className="text-right">
										<div className="inline-flex justify-end">
											<Switch
												checked={included}
												aria-label={t('builder.ariaIncludeModule', { module: mod.dir }, 'Include module {module}')}
												onCheckedChange={(val: boolean) =>
													setPlan((prev) => ({
														...prev,
														includedModules: {
															...prev.includedModules,
															[mod.dir]: val,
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
			</CardContent>
		</Card>
	);
}
