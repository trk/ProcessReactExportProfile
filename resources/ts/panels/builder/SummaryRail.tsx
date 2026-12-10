import { DynamicIcon, sanitizeSameOriginUrl } from '@pw/react/core';
import {
	Alert,
	AlertDescription,
	AlertTitle,
	Badge,
	Button,
	Card,
	CardContent,
	CardDescription,
	CardHeader,
	CardTitle,
	Progress,
} from '@pw/react/ui';
import { useTranslations } from '@pw/react/hooks';
import type { AuditReportDto, ExportPlanDto, JobProgressStateDto } from '../../types';
import { formatBytes } from '../../lib/planHelpers';

interface SummaryRailProps {
	plan: ExportPlanDto;
	audit: AuditReportDto;
	dirNamePreview: string;
	estimatedPayload: number;
	exposedSecretsCount: number;
	scrubbedSecretsCount: number;
	canRun: boolean;
	canDownload: boolean;
	isSuperuser: boolean;
	isExporting: boolean;
	queueAvailable: boolean;
	busyAction: string | null;
	jobState: JobProgressStateDto | null;
	exportError: string;
	pipelineSteps: Array<{ id: string; label: string }>;
	downloadUrl: string;
	onStartExport: () => void;
	onQueueExport: (plan: ExportPlanDto) => void;
}

export function SummaryRail({
	plan,
	audit,
	dirNamePreview,
	estimatedPayload,
	exposedSecretsCount,
	scrubbedSecretsCount,
	canRun,
	canDownload,
	isSuperuser,
	isExporting,
	queueAvailable,
	busyAction,
	jobState,
	exportError,
	pipelineSteps,
	downloadUrl,
	onStartExport,
	onQueueExport,
}: SummaryRailProps) {
	const { t } = useTranslations('ProcessReactExportProfile');

	return (
		<div
			className="lg:sticky space-y-4"
			style={{ top: 'calc(var(--rw-shell-sticky-top, 0px) + 1.5rem)' }}
		>
			<Card>
				<CardHeader className="pb-3">
					<CardTitle>{t('builder.railTitle', 'Pre-flight Summary')}</CardTitle>
					<CardDescription className="font-mono text-xs">{dirNamePreview}</CardDescription>
				</CardHeader>
				<CardContent className="space-y-4">
					<div className="divide-y divide-border rounded-md border border-border text-xs">
						<div className="flex items-center justify-between px-3 py-2">
							<span className="text-muted-foreground">{t('builder.railPayloadSize', 'Estimated Files Payload')}</span>
							<span className="font-mono font-medium tabular-nums text-foreground">{formatBytes(estimatedPayload)}</span>
						</div>
						<div className="flex items-center justify-between px-3 py-2">
							<span className="text-muted-foreground">{t('builder.railJunkSaved', 'Dev Junk Stripped')}</span>
							<span className="font-mono font-medium tabular-nums text-success">-{audit.metrics.junkSavedFormatted}</span>
						</div>
						<div className="flex items-center justify-between px-3 py-2">
							<span className="text-muted-foreground">{t('builder.railTablesCount', 'Database Tables')}</span>
							<span className="font-mono font-medium tabular-nums text-foreground">{audit.metrics.tableCount}</span>
						</div>
						<div className="flex items-center justify-between px-3 py-2">
							<span className="text-muted-foreground">{t('builder.railSecretsStatus', 'Secret Hygiene')}</span>
							<Badge variant={exposedSecretsCount === 0 ? 'success' : 'danger'}>
								{exposedSecretsCount === 0
									? t('builder.railSecretsScrubbed', { count: scrubbedSecretsCount }, '{count} scrubbed')
									: t('builder.railSecretsExposed', { count: exposedSecretsCount }, '{count} kept raw')}
							</Badge>
						</div>
					</div>

					<div className="space-y-2">
						<Button
							variant="primary"
							icon="rocket"
							className="w-full"
							disabled={!canRun || isExporting || !audit.environment.exportDirWritable}
							onClick={onStartExport}
						>
							{isExporting
								? t('builder.runningExportBtn', { percent: jobState?.percent ?? 5 }, 'Exporting ({percent}%)...')
								: t('builder.startExportBtn', 'Build & Verify Profile')}
						</Button>

						{queueAvailable && (
							<Button
								variant="outline"
								icon="clock"
								className="w-full"
								disabled={!canRun || isExporting || busyAction !== null}
								onClick={() => onQueueExport(plan)}
							>
								{t('builder.queueExportBtn', 'Queue Background Export')}
							</Button>
						)}
					</div>

					{audit.warnings.length > 0 && (
						<div className="space-y-2 border-t border-border pt-3">
							<div className="text-xs font-medium text-foreground">
								{t('builder.railWarningsHeading', 'Pre-flight Notices')}
							</div>
							<div
								tabIndex={0}
								role="region"
								aria-label={t('builder.railWarningsHeading', 'Pre-flight Notices')}
								className="max-h-56 space-y-1.5 overflow-y-auto pr-0.5 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
							>
								{audit.warnings.slice(0, 4).map((w, idx) => (
									<div
										key={`${w.code}-${idx}`}
										className="flex items-start gap-2 rounded-md border border-border bg-muted/25 px-2.5 py-2 text-[11px]"
									>
										<DynamicIcon
											name={w.severity === 'warning' ? 'alert-triangle' : 'info-circle'}
											className={
												w.severity === 'warning'
													? 'mt-0.5 size-3.5 shrink-0 text-warning'
													: 'mt-0.5 size-3.5 shrink-0 text-primary'
											}
										/>
										<span className="text-muted-foreground leading-snug">{w.message}</span>
									</div>
								))}
							</div>
						</div>
					)}
				</CardContent>
			</Card>

			<div aria-live="polite" aria-atomic="false">
				{(jobState || exportError) && (
					<Card>
						<CardHeader className="pb-2">
							<CardTitle>{t('builder.progressHeading', 'Export Pipeline Progress')}</CardTitle>
						</CardHeader>
						<CardContent className="space-y-3">
							{exportError && (
								<div role="alert">
									<Alert variant="danger">
										<DynamicIcon name="alert-triangle" className="size-4" />
										<AlertTitle>{t('feedback.failed', 'Operation Failed')}</AlertTitle>
										<AlertDescription>{exportError}</AlertDescription>
									</Alert>
								</div>
							)}

							{jobState && (
								<>
									<Progress
										value={jobState.percent}
										variant={
											jobState.status === 'failed'
												? 'danger'
												: jobState.status === 'completed'
													? 'success'
													: 'primary'
										}
										label={t('builder.progressHeading', 'Export Pipeline Progress')}
									/>

									<div className="space-y-1.5">
										{pipelineSteps.map((step, idx) => {
											const isDone = jobState.status === 'completed' || jobState.stepIndex > idx;
											const isActive = jobState.status === 'running' && jobState.stepIndex === idx;
											return (
												<div key={step.id} className="flex items-center justify-between text-xs">
													<span
														className={
															isDone
																? 'font-medium text-success'
																: isActive
																	? 'font-medium text-foreground'
																	: 'text-muted-foreground'
														}
													>
														{step.label}
													</span>
													{isDone ? (
														<DynamicIcon name="check" className="size-3.5 text-success" />
													) : isActive ? (
														<Badge variant="primary">...</Badge>
													) : null}
												</div>
											);
										})}
									</div>

									{jobState.logs.length > 0 && (
										<div
											tabIndex={0}
											role="log"
											aria-live="polite"
											aria-label={t('builder.progressHeading', 'Export Pipeline Progress')}
											className="max-h-48 overflow-y-auto rounded border border-border bg-muted/40 p-2 font-mono text-[11px] text-muted-foreground space-y-1 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
										>
											{jobState.logs.map((line, idx) => (
												<div key={idx}>{line}</div>
											))}
										</div>
									)}

									{jobState.status === 'completed' &&
										jobState.profile?.hasZip &&
										canDownload &&
										sanitizeSameOriginUrl(downloadUrl) !== '' &&
										(!(jobState.profile.containsUsers || jobState.profile.containsUnredactedSecrets || jobState.profile.hasManifest === false) ||
											isSuperuser) && (
											<Button variant="primary" size="sm" icon="download" className="w-full" asChild>
												<a href={`${sanitizeSameOriginUrl(downloadUrl)}?profile=${encodeURIComponent(jobState.slug)}`}>
													{t('profiles.downloadZip', 'Download ZIP')}
												</a>
											</Button>
										)}
								</>
							)}
						</CardContent>
					</Card>
				)}
			</div>
		</div>
	);
}
