import {
	Badge,
	Button,
	Card,
	CardContent,
	CardDescription,
	CardHeader,
	CardTitle,
	CliBox,
	CodePreview,
} from '@pw/react/ui';
import { useTranslations } from '@pw/react/hooks';
import type { ExportPlanDto, PresetSummaryDto } from '../types';

interface PresetsPanelProps {
	presets: PresetSummaryDto[];
	canRun: boolean;
	busyAction: string | null;
	onLoadPreset: (plan: ExportPlanDto) => void;
	onConfirmDelete: (slug: string) => void;
}

export function PresetsPanel({
	presets,
	canRun,
	busyAction,
	onLoadPreset,
	onConfirmDelete,
}: PresetsPanelProps) {
	const { t } = useTranslations('ProcessReactExportProfile');
	const customPresets = presets.filter((p) => !p.builtIn);

	return (
		<div className="space-y-6">
			<div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
				{presets.map((preset) => (
					<Card key={preset.slug} className="flex flex-col justify-between">
						<CardHeader className="pb-3">
							<div className="flex flex-wrap items-center justify-between gap-2">
								<CardTitle>{preset.label}</CardTitle>
								<Badge variant={preset.builtIn ? 'muted' : 'primary'}>
									{preset.builtIn
										? t('presets.builtInBadge', 'Built-in')
										: t('presets.customBadge', 'Saved JSON')}
								</Badge>
							</div>
							<CardDescription>{preset.description || '—'}</CardDescription>
						</CardHeader>
						<CardContent className="space-y-4">
							<div className="flex flex-wrap gap-1.5">
								<Badge variant="outline" mono>
									{preset.plan.target}
								</Badge>
								<Badge variant="outline">
									{preset.plan.packagingMode === 'full'
										? t('profiles.badgeFull', 'Full Source')
										: t('profiles.badgeSlim', 'Slim')}
								</Badge>
								{preset.plan.scrubSecrets && (
									<Badge variant="success" icon="shield-check">
										{t('presets.badgeScrub', 'Scrub')}
									</Badge>
								)}
							</div>

							<CliBox
								command={`php vendor/bin/wire profile:export my-site --preset=${preset.slug} --json`}
								label={t('workspace.cliEquivalent', 'CLI Equivalent')}
							/>

							<div className="flex flex-wrap items-center justify-between gap-2 pt-1">
								<Button
									variant="primary"
									size="sm"
									icon="package-export"
									onClick={() => onLoadPreset(preset.plan)}
								>
									{t('presets.loadInBuilder', 'Open in Workbench')}
								</Button>
								{!preset.builtIn && canRun && (
									<Button
										variant="ghost"
										size="sm"
										icon="trash"
										className="text-destructive hover:bg-destructive/10 hover:text-destructive"
										disabled={busyAction !== null}
										aria-label={`${t('presets.deletePreset', 'Delete Preset')} ${preset.slug}`}
										onClick={() => onConfirmDelete(preset.slug)}
									/>
								)}
							</div>
						</CardContent>
					</Card>
				))}
			</div>

			<Card>
				<CardHeader className="pb-3">
					<CardTitle>{t('presets.cliHeading', 'ProcessWire Console Commands')}</CardTitle>
					<CardDescription>
						{t(
							'presets.description',
							'Reusable recipes stored in site/profiles/*.json for deterministic admin exports and CI/CD pipelines.'
						)}
					</CardDescription>
				</CardHeader>
				<CardContent className="space-y-3">
					<CliBox command="php vendor/bin/wire profile:audit --json" label={t('presets.cliStepAudit', '1. Pre-flight Audit')} />
					<CliBox command="php vendor/bin/wire profile:export starter-profile --preset=public-starter --target=both --json" label={t('presets.cliStepExport', '2. Export Profile')} />
					<CliBox command="php vendor/bin/wire profile:verify starter-profile --json" label={t('presets.cliStepVerify', '3. Verify Integrity & Secrets')} />
					<CliBox command="php vendor/bin/wire profile:list --json" label={t('presets.cliStepList', '4. List Profiles & Presets')} />
				</CardContent>
			</Card>

			{customPresets.length > 0 && (
				<Card>
					<CardHeader className="pb-3">
						<CardTitle>site/profiles/*.json</CardTitle>
					</CardHeader>
					<CardContent className="space-y-4">
						{customPresets.map((preset) => (
							<CodePreview
								key={preset.slug}
								title={`${preset.slug}.json`}
								content={JSON.stringify(preset.plan ?? {}, null, 2)}
								maxHeight="320px"
							/>
						))}
					</CardContent>
				</Card>
			)}
		</div>
	);
}
