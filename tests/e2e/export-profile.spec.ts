import {
	test,
	expect,
	type Page,
} from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import crypto from 'node:crypto';
import {
	attachRuntimeErrorTracker,
	createIsolatedSuperuser,
	deleteIsolatedUser,
	getAdminUrl,
	runWirePhp,
} from '../../../../../tests/e2e/helpers';

const E2E_PROFILE_SLUG = `rpe-e2e-${crypto.randomBytes(3).toString('hex')}`;
const E2E_PRESET_SLUG = `rpe-preset-${crypto.randomBytes(3).toString('hex')}`;

async function loginAdmin(page: Page, adminBaseUrl: string, username: string, password: string): Promise<void> {
	await page.goto(adminBaseUrl, { waitUntil: 'domcontentloaded' });
	const loginInput = page.locator('input[name="login_name"]');
	if (await loginInput.isVisible().catch(() => false)) {
		await loginInput.fill(username);
		await page.locator('input[name="login_pass"]').fill(password);
		await page.locator('button[type="submit"], input[type="submit"]').first().click();
		await page.waitForLoadState('networkidle');
	}
}

function cleanupE2eArtifacts(): void {
	runWirePhp(`
		if ($wire->modules->isInstalled('ProcessReactExportProfile')) {
			$mod = $wire->modules->getModule('ProcessReactExportProfile', ['noPermissionCheck' => true]);
			if ($mod && method_exists($mod, 'runtime')) {
				$mod->runtime()->repository()->deleteProfile(${JSON.stringify(E2E_PROFILE_SLUG)});
				$mod->runtime()->presetStore()->deletePreset(${JSON.stringify(E2E_PRESET_SLUG)});
			}
		}
		echo json_encode(['ok' => true]);
	`);
}

test.describe('ProcessReactExportProfile Admin Workspace & Export Flow', () => {
	let superUser: { username: string; password: string; adminUrl: string; httpHost: string } | null = null;

	test.beforeAll(() => {
		cleanupE2eArtifacts();
		superUser = createIsolatedSuperuser('rpe_e2e_su');
	});

	test.afterAll(() => {
		cleanupE2eArtifacts();
		if (superUser) {
			deleteIsolatedUser(superUser.username);
		}
	});

	test('superuser navigates Export Site Profile workspace, verifies WCAG 2.1 AA, saves preset, exports & deletes profile', async ({
		page,
		baseURL,
	}) => {
		test.setTimeout(90_000);
		if (!superUser) {
			throw new Error('E2E superuser was not provisioned');
		}
		const tracker = attachRuntimeErrorTracker(page);
		const resolvedBase = baseURL || `http://${superUser.httpHost}`;
		const adminUrl = `${resolvedBase}${getAdminUrl()}`;
		const moduleUrl = `${resolvedBase}${getAdminUrl('setup/react-export-profile/')}`;

		await loginAdmin(page, adminUrl, superUser.username, superUser.password);
		await page.goto(moduleUrl, { waitUntil: 'networkidle' });

		// 1. Verify workspace mounts cleanly under React canonical SidebarShellLayout
		const appRoot = page.locator('#app');
		const workspaceRoot = page.locator('[data-rpe-workspace]');
		await expect(workspaceRoot).toBeVisible();
		const sectionNav = appRoot.locator('[data-rw-module-nav]');
		const recordTitle = appRoot.locator('[data-rw-record-title]');
		await expect(sectionNav).toBeVisible();
		await expect(recordTitle).toHaveText('Profiles Library');

		// 2. WCAG 2.1 AA audit on Profiles Library ([data-rpe-workspace] + full #app shell)
		const profilesAxe = await new AxeBuilder({ page })
			.include('[data-rpe-workspace]')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(profilesAxe.violations).toEqual([]);

		const profilesAppAxe = await new AxeBuilder({ page })
			.include('#app')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(profilesAppAxe.violations).toEqual([]);

		// 3. Switch to Export Workbench
		await sectionNav.getByRole('button', { name: /Export Workbench/i }).click();
		await expect(page.locator('#rpe-profile-name')).toBeVisible();

		// Set profile slug & title
		await page.locator('#rpe-profile-name').fill(E2E_PROFILE_SLUG);
		await page.locator('#rpe-profile-title').fill('E2E Verification Profile');

		// Save custom preset
		await page.getByRole('button', { name: /Save as Preset/i }).click();
		await page.locator('#rpe-save-preset-slug').fill(E2E_PRESET_SLUG);
		await page.locator('#rpe-save-preset-label').fill('E2E Custom Preset');
		await page.locator('#rpe-save-preset-label').locator('..').locator('..').getByRole('button', { name: /Save as Preset/i }).click();
		await page.waitForLoadState('networkidle');

		// Verify Presets tab renders saved preset across full browser reload and delete it cleanly
		await expect(page.getByText('E2E Custom Preset')).toBeVisible();
		await page.reload({ waitUntil: 'networkidle' });
		await sectionNav.getByRole('button', { name: /Presets/i }).click();
		await expect(page.getByText('E2E Custom Preset')).toBeVisible();
		const deletePresetBtn = page.getByRole('button', { name: new RegExp(`Delete Preset ${E2E_PRESET_SLUG}`, 'i') });
		await deletePresetBtn.click();
		const dialog = page.getByRole('dialog');
		await expect(dialog).toBeVisible();
		await dialog.getByRole('checkbox').check();
		await dialog.getByRole('button', { name: 'Confirm', exact: true }).click();
		await page.waitForLoadState('networkidle');
		await expect(page.getByText('E2E Custom Preset')).toHaveCount(0);

		// 4. Open Export Workbench & verify 12-col desktop layout (Pre-flight Summary sits to the right of Workbench tabs)
		await sectionNav.getByRole('button', { name: /Export Workbench/i }).click();
		const formCardBox = await workspaceRoot.getByRole('tab', { name: /Identity & Installer Preview/i }).boundingBox();
		const summaryCardBox = await workspaceRoot.getByText('Pre-flight Summary').boundingBox();
		expect(formCardBox).not.toBeNull();
		expect(summaryCardBox).not.toBeNull();
		if (formCardBox && summaryCardBox) {
			expect(summaryCardBox.x).toBeGreaterThan(formCardBox.x + formCardBox.width);
			expect(Math.abs(summaryCardBox.y - formCardBox.y)).toBeLessThan(60);
		}
		await page.locator('#rpe-profile-name').fill(E2E_PROFILE_SLUG);
		await page.locator('#rpe-profile-title').fill('E2E Verification Profile');
		const targetGroup = page.locator('#rpe-profile-target');
		const directorySegment = targetGroup.locator('[data-rw-segment="directory"]');
		await expect(directorySegment).toBeVisible();
		await directorySegment.click();
		await expect(directorySegment).toHaveAttribute('aria-checked', 'true');
		const bothSegment = targetGroup.locator('[data-rw-segment="both"]');
		await bothSegment.click();
		await expect(bothSegment).toHaveAttribute('aria-checked', 'true');

		await page.getByRole('tab', { name: /Site Scope/i }).click();
		const exclusionsInput = page.locator('#rpe-custom-exclusions');
		await expect(exclusionsInput).toBeVisible();
		await exclusionsInput.fill('templates/**/*.map');
		await exclusionsInput.press('Enter');
		await expect(page.getByText('templates/**/*.map')).toBeVisible();
		for (const dir of ['assets', 'modules']) {
			const toggle = page.getByRole('switch', { name: `Include site/${dir}/` });
			if ((await toggle.getAttribute('aria-checked')) === 'true') {
				await toggle.click();
			}
		}

		// Inspect Secrets tab & WCAG check on Workbench
		await page.getByRole('tab', { name: /Database & Secret Scrubber/i }).click();
		await expect(page.getByText(/Detected Secrets & Credentials/i)).toBeVisible();
		const workbenchAxe = await new AxeBuilder({ page })
			.include('[data-rpe-workspace]')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(workbenchAxe.violations).toEqual([]);

		const workbenchAppAxe = await new AxeBuilder({ page })
			.include('#app')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(workbenchAppAxe.violations).toEqual([]);

		// Run real chunked export via UI
		await page.getByRole('button', { name: /Build & Verify Profile/i }).click();
		await expect(page.getByText(/Verification complete \(VERIFIED\)/i)).toBeVisible({ timeout: 60000 });
		await expect(sectionNav.getByRole('button', { name: /Profiles Library/i })).toContainText(/[1-9]/);

		// 5. Return to Profiles Library, inspect Installer Preview Sheet, then delete profile
		await sectionNav.getByRole('button', { name: /Profiles Library/i }).click();
		await expect(recordTitle).toHaveText('Profiles Library');
		await expect(workspaceRoot.getByRole('table').getByText('E2E Verification Profile')).toBeVisible();

		await page.getByRole('button', { name: /Installer Preview/i }).first().click();
		await expect(page.getByRole('dialog')).toBeVisible();
		await expect(page.getByText(/SHA-256 Integrity Checksums/i)).toBeVisible();
		await page.getByRole('dialog').getByRole('button', { name: /Close/i }).first().click();

		const deleteProfileBtn = page.getByRole('button', { name: new RegExp(`Delete site-${E2E_PROFILE_SLUG}`, 'i') });
		await deleteProfileBtn.click();
		const confirmDel = page.getByRole('dialog');
		await expect(confirmDel).toBeVisible();
		await confirmDel.getByRole('checkbox').check();
		await confirmDel.getByRole('button', { name: 'Confirm', exact: true }).click();
		await page.waitForLoadState('networkidle');
		await expect(appRoot.getByText(`Deleted profile site-${E2E_PROFILE_SLUG}.`)).toBeVisible();
		await expect(workspaceRoot.getByText(`site-${E2E_PROFILE_SLUG}`)).toHaveCount(0);

		// 6. Verify mobile (390x844) layout produces zero horizontal document overflow
		await page.setViewportSize({ width: 390, height: 844 });
		await page.waitForTimeout(150);
		const profilesOverflow = await page.evaluate(
			() => document.documentElement.scrollWidth - document.documentElement.clientWidth
		);
		expect(profilesOverflow).toBeLessThanOrEqual(1);

		await appRoot.getByRole('button', { name: /Open Export Workbench/i }).first().click();
		await expect(page.locator('#rpe-profile-name')).toBeVisible();
		await page.waitForTimeout(150);
		const builderOverflow = await page.evaluate(
			() => document.documentElement.scrollWidth - document.documentElement.clientWidth
		);
		expect(builderOverflow).toBeLessThanOrEqual(1);

		await page.setViewportSize({ width: 1280, height: 800 });

		// 7. Verify Workspace Hub (?ws=1) mode renders cleanly and preserves ?ws=1 on tab navigation
		await page.goto(`${moduleUrl}?ws=1&refresh=1`, { waitUntil: 'networkidle' });
		await expect(workspaceRoot).toBeVisible();
		await expect(sectionNav).toBeVisible();
		await expect(recordTitle).toHaveText('Profiles Library');
		await sectionNav.getByRole('button', { name: /Presets/i }).click();
		await expect(recordTitle).toHaveText('Presets & CLI');
		expect(page.url()).toContain('ws=1');
		expect(page.url()).not.toContain('refresh=1');

		const wsAppAxe = await new AxeBuilder({ page })
			.include('#app')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(wsAppAxe.violations).toEqual([]);

		tracker.assertNoErrors();
	});

	test('non-superuser RBAC restricts mutations and exposes only masked config diffs without raw statements', async ({
		browser,
		baseURL,
	}) => {
		test.setTimeout(60_000);
		if (!superUser) {
			throw new Error('E2E superuser was not provisioned');
		}
		const resolvedBase = baseURL || `http://${superUser.httpHost}`;
		const adminUrl = `${resolvedBase}${getAdminUrl()}`;
		const moduleUrl = `${resolvedBase}${getAdminUrl('setup/react-export-profile/')}`;
		const suffix = crypto.randomBytes(3).toString('hex');
		const viewUsername = `rpe_e2e_view_${suffix}`;
		const viewRoleName = `rpe-e2e-view-${suffix}`;
		const runUsername = `rpe_e2e_run_${suffix}`;
		const runRoleName = `rpe-e2e-run-${suffix}`;
		const pass = `PwRbac_${crypto.randomBytes(8).toString('hex')}!9aA`;

		runWirePhp(`
			foreach ([
				[${JSON.stringify(viewRoleName)}, ${JSON.stringify(viewUsername)}, ['react-export-profile']],
				[${JSON.stringify(runRoleName)}, ${JSON.stringify(runUsername)}, ['react-export-profile', 'react-export-profile-run']],
			] as [$rName, $uName, $perms]) {
				$role = $wire->roles->add($rName);
				foreach ($perms as $pName) {
					$perm = $wire->permissions->get($pName);
					if ($perm && $perm->id) { $role->addPermission($perm); }
				}
				$wire->roles->save($role);
				$u = $wire->users->add($uName);
				$u->of(false);
				$u->pass = ${JSON.stringify(pass)};
				$u->addRole($role);
				$wire->users->save($u);
			}
			echo json_encode(['ok' => true]);
		`);

		try {
			// 1. Read-only PERMISSION_VIEW session
			const viewCtx = await browser.newContext({
				storageState: { cookies: [], origins: [] },
				ignoreHTTPSErrors: true,
			});
			const viewPage = await viewCtx.newPage();
			const viewTracker = attachRuntimeErrorTracker(viewPage);
			await viewPage.goto(moduleUrl, { waitUntil: 'domcontentloaded' });
			await expect(viewPage.locator('input[name="login_name"]')).toBeVisible();
			await loginAdmin(viewPage, moduleUrl, viewUsername, pass);
			await viewPage.goto(moduleUrl, { waitUntil: 'networkidle' });

			const viewApp = viewPage.locator('#app');
			await expect(viewApp.locator('[data-rpe-workspace]')).toBeVisible();
			await expect(viewPage.getByText(/Read-only access:/i)).toBeVisible();
			await expect(viewPage.getByRole('button', { name: /Open Export Workbench/i })).toHaveCount(0);

			// Verify Inertia v3 page props omit raw statement & valueSource from audit.configDiffs
			const pageScript = viewPage.locator('script[type="application/json"][data-page="app"]');
			await expect(pageScript).toHaveCount(1);
			const pagePropsText = await pageScript.textContent();
			expect(pagePropsText).not.toBeNull();
			const parsedPage = JSON.parse(pagePropsText || '{}') as {
				props?: { audit?: { configDiffs?: Array<Record<string, unknown>> } };
			};
			expect(parsedPage.props?.audit).toBeDefined();
			for (const diff of parsedPage.props?.audit?.configDiffs || []) {
				expect(Object.prototype.hasOwnProperty.call(diff, 'statement')).toBe(false);
				expect(Object.prototype.hasOwnProperty.call(diff, 'valueSource')).toBe(false);
			}

			await viewApp.locator('[data-rw-module-nav]').getByRole('button', { name: /Export Workbench/i }).click();
			await expect(viewPage.getByRole('button', { name: /Save as Preset/i })).toHaveCount(0);
			await expect(viewPage.getByRole('button', { name: /Build & Verify Profile/i })).toBeDisabled();
			viewTracker.assertNoErrors();
			await viewCtx.close();

			// 2. Non-superuser PERMISSION_RUN session cannot toggle sensitive options or read raw secrets
			const runCtx = await browser.newContext({
				storageState: { cookies: [], origins: [] },
				ignoreHTTPSErrors: true,
			});
			const runPage = await runCtx.newPage();
			const runTracker = attachRuntimeErrorTracker(runPage);
			await runPage.goto(`${moduleUrl}builder/`, { waitUntil: 'domcontentloaded' });
			await expect(runPage.locator('input[name="login_name"]')).toBeVisible();
			await loginAdmin(runPage, `${moduleUrl}builder/`, runUsername, pass);
			await runPage.goto(`${moduleUrl}builder/`, { waitUntil: 'networkidle' });
			await expect(runPage.locator('#rpe-profile-name')).toBeVisible();
			await runPage.getByRole('tab', { name: /Database & Secret Scrubber/i }).click();
			await expect(runPage.locator('#rpe-scrub-secrets')).toBeDisabled();
			await runPage.getByRole('tab', { name: /Config Diff & finish\.php/i }).click();
			await expect(runPage.locator('#rpe-custom-finish-php')).toHaveCount(0);
			runTracker.assertNoErrors();
			await runCtx.close();
		} finally {
			deleteIsolatedUser(viewUsername);
			deleteIsolatedUser(runUsername);
			runWirePhp(`
				foreach ([${JSON.stringify(viewRoleName)}, ${JSON.stringify(runRoleName)}] as $rName) {
					$r = $wire->roles->get($rName);
					if ($r && $r->id) { $wire->roles->delete($r); }
				}
				echo 'true';
			`);
		}
	});
});
