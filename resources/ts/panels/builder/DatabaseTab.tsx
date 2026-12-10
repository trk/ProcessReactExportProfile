import type * as React from 'react';
import {
	Badge,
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
import type { AuditReportDto, ExportPlanDto, TableAuditDto, TablePolicy } from '../../types';

interface DatabaseTabProps {
	plan: ExportPlanDto;
	setPlan: React.Dispatch<React.SetStateAction<ExportPlanDto>>;
	audit: AuditReportDto;
	isSuperuser: boolean;
	exposedSecretsCount: number;
	scrubbedSecretsCount: number;
}

export function DatabaseTab({
	plan,
	setPlan,
	audit,
	isSuperuser,
	exposedSecretsCount,
	scrubbedSecretsCount,
}: DatabaseTabProps) {
	const { t } = useTranslations('ProcessReactExportProfile');

	const categoryLabel = (category: TableAuditDto['category']): string => {
		switch (category) {
			case 'core':
				return t('builder.categoryCore', 'Core');
			case 'field':
				return t('builder.categoryField', 'Field');
			case 'module':
				return t('builder.categoryModule', 'Module');
			case 'operational':
				return t('builder.categoryOperational', 'Operational');
			case 'test_artifact':
				return t('builder.categoryTestArtifact', 'Test Artifact');
		}
	};

	return (
		<Card>
			<CardHeader className="pb-3">
				<CardTitle>{t('builder.secDatabase', '4. Database & Secret Scrubber')}</CardTitle>
			</CardHeader>
			<CardContent className="space-y-5">
				<div className="space-y-3 rounded-md border border-border bg-muted/20 p-3.5">
					<Switch
						id="rpe-modern-engine"
						checked={plan.preserveModernEngine}
						onCheckedChange={(checked: boolean) =>
							setPlan((prev) => ({ ...prev, preserveModernEngine: checked }))
						}
						label={t(
							'builder.preserveModernEngineLabel',
							'Preserve modern InnoDB + utf8mb4 engine & charset (recommended)'
						)}
					/>
					<Switch
						id="rpe-row-filters"
						checked={plan.applyContributorRowFilters}
						onCheckedChange={(checked: boolean) =>
							setPlan((prev) => ({ ...prev, applyContributorRowFilters: checked }))
						}
						label={t(
							'builder.applyRowFiltersLabel',
							'Apply module contributor row filters (exclude runtime logs, sessions, and submissions)'
						)}
					/>
					<Switch
						id="rpe-scrub-secrets"
						checked={plan.scrubSecrets}
						disabled={!isSuperuser}
						onCheckedChange={(checked: boolean) =>
							setPlan((prev) => ({ ...prev, scrubSecrets: checked }))
						}
						label={t(
							'builder.scrubSecretsLabel',
							'Automatically scrub detected API keys, passwords, and tokens from install.sql'
						)}
						description={!isSuperuser ? t('workspace.superuserRequired', 'Superuser only') : undefined}
					/>
				</div>

				{/* Access Control Extras */}
				<div className="space-y-2.5">
					<h3 className="text-xs font-semibold text-foreground">
						{t('builder.extrasHeading', 'Access Control & Users')}
					</h3>
					<div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
						{(['permissions', 'roles', 'users'] as const).map((extraKey) => {
							const isChecked = plan.extras.includes(extraKey);
							const disabled = extraKey === 'users' && !isSuperuser;
							const label =
								extraKey === 'permissions'
									? t('builder.extraPermissions', 'Include Permissions')
									: extraKey === 'roles'
										? t('builder.extraRoles', 'Include Roles')
										: t('builder.extraUsers', 'Include Users & Passwords (Superuser only)');
							return (
								<div
									key={extraKey}
									className="flex items-center justify-between gap-2 rounded-md border border-border px-3 py-2"
								>
									<span className="text-xs text-foreground">{label}</span>
									<Switch
										checked={isChecked}
										disabled={disabled}
										aria-label={label}
										onCheckedChange={(val: boolean) => {
											setPlan((prev) => {
												let next = prev.extras.filter((e) => e !== extraKey);
												if (val) {
													next.push(extraKey);
													if (extraKey === 'users') {
														next = Array.from(new Set([...next, 'permissions', 'roles']));
													}
												}
												return { ...prev, extras: next };
											});
										}}
									/>
								</div>
							);
						})}
					</div>
				</div>

				<Separator />

				{/* Secret Findings Inspector */}
				<div className="space-y-2">
					<div className="flex flex-wrap items-center justify-between gap-2">
						<h3 className="text-xs font-semibold text-foreground">
							{t('builder.secretsHeading', 'Detected Secrets & Credentials')}
						</h3>
						<Badge variant={exposedSecretsCount === 0 ? 'success' : 'warning'}>
							{exposedSecretsCount === 0
								? t('builder.railSecretsScrubbed', { count: scrubbedSecretsCount }, '{count} scrubbed')
								: t('builder.railSecretsExposed', { count: exposedSecretsCount }, '{count} kept raw')}
						</Badge>
					</div>

					{audit.secrets.length === 0 ? (
						<p className="rounded-md border border-border bg-muted/20 p-3 text-xs text-muted-foreground">
							{t('builder.secretsEmpty', 'No exposed secrets detected across config, modules, or contributor records.')}
						</p>
					) : (
						<div
							tabIndex={0}
							role="region"
							aria-label={t('builder.secretsHeading', 'Detected Secrets & Credentials')}
							className="max-h-72 overflow-y-auto rounded-md border border-border focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
						>
							<Table>
								<TableHeader>
									<TableRow>
										<TableHead>{t('builder.colLocation', 'Location')}</TableHead>
										<TableHead>{t('builder.colKey', 'Key')}</TableHead>
										<TableHead>{t('builder.colMaskedValue', 'Masked Value')}</TableHead>
										<TableHead className="text-right whitespace-nowrap">{t('builder.secretKeepLabel', 'Keep raw value')}</TableHead>
									</TableRow>
								</TableHeader>
								<TableBody>
									{audit.secrets.map((sec) => {
										const kept = !plan.scrubSecrets || plan.secretKeepAllowlist.includes(sec.id);
										return (
											<TableRow key={sec.id}>
												<TableCell
													className="max-w-[200px] truncate font-mono text-xs text-foreground"
													title={sec.location}
												>
													{sec.location}
												</TableCell>
												<TableCell
													className="max-w-[160px] truncate font-mono text-xs text-muted-foreground"
													title={sec.key}
												>
													{sec.key}
												</TableCell>
												<TableCell className="font-mono text-xs text-muted-foreground whitespace-nowrap">
													{sec.maskedPreview}
												</TableCell>
												<TableCell className="text-right whitespace-nowrap">
													<div className="inline-flex justify-end">
														<Switch
															checked={kept}
															disabled={!isSuperuser || !plan.scrubSecrets}
															aria-label={t('builder.ariaKeepSecret', { key: sec.key }, 'Keep raw secret {key}')}
															onCheckedChange={(val: boolean) => {
																setPlan((prev) => {
																	const next = new Set(prev.secretKeepAllowlist);
																	if (val) {
																		next.add(sec.id);
																	} else {
																		next.delete(sec.id);
																	}
																	return { ...prev, secretKeepAllowlist: Array.from(next) };
																});
															}}
														/>
													</div>
												</TableCell>
											</TableRow>
										);
									})}
								</TableBody>
							</Table>
						</div>
					)}
				</div>

				<Separator />

				{/* Database Tables Policy Matrix */}
				<div className="space-y-2">
					<h3 className="text-xs font-semibold text-foreground">
						{t('builder.tablesHeading', 'Database Table Policies')}
					</h3>
					<div
						tabIndex={0}
						role="region"
						aria-label={t('builder.tablesHeading', 'Database Table Policies')}
						className="max-h-96 overflow-y-auto rounded-md border border-border focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
					>
						<Table>
							<TableHeader>
								<TableRow>
									<TableHead>{t('builder.colTable', 'Table')}</TableHead>
									<TableHead>{t('builder.colCategory', 'Category')}</TableHead>
									<TableHead className="text-right">{t('builder.colRows', 'Rows')}</TableHead>
									<TableHead className="text-right">{t('builder.colPolicy', 'Policy')}</TableHead>
								</TableRow>
							</TableHeader>
							<TableBody>
								{audit.tables.map((tbl) => {
									const policy = plan.tablePolicies[tbl.name] ?? tbl.defaultPolicy;
									return (
										<TableRow key={tbl.name}>
											<TableCell
												className="max-w-[200px] truncate font-mono text-xs text-foreground"
												title={tbl.name}
											>
												{tbl.name}
											</TableCell>
											<TableCell className="whitespace-nowrap">
												<Badge variant={tbl.category === 'test_artifact' ? 'warning' : 'outline'}>
													{categoryLabel(tbl.category)}
												</Badge>
											</TableCell>
											<TableCell className="text-right font-mono text-xs tabular-nums whitespace-nowrap">
												{tbl.rows}
											</TableCell>
											<TableCell className="text-right whitespace-nowrap">
												<div className="inline-flex min-w-max justify-end">
													<Fields.SegmentedFieldControl
														controlType="segmented"
														id={`rpe-table-policy-${tbl.name}`}
														name={`table_policy_${tbl.name}`}
														label={t('builder.ariaTablePolicy', { table: tbl.name }, 'Policy for table {table}')}
														inlinePortal
														value={policy}
														onValueChange={(_name: string, value: unknown) => {
															if (typeof value === 'string' && value !== '') {
																setPlan((prev) => ({
																	...prev,
																	tablePolicies: {
																		...prev.tablePolicies,
																		[tbl.name]: value as TablePolicy,
																	},
																}));
															}
														}}
														options={[
															{ value: 'data', label: t('builder.policyData', 'Data') },
															{ value: 'schema_only', label: t('builder.policySchemaOnly', 'Schema') },
															{ value: 'exclude', label: t('builder.policyExclude', 'Exclude') },
														]}
													/>
												</div>
											</TableCell>
										</TableRow>
									);
								})}
							</TableBody>
						</Table>
					</div>
				</div>
			</CardContent>
		</Card>
	);
}
