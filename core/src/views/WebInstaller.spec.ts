/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { SetupConfig, SetupLinks } from '../types/install.d.ts'

import { cleanup, findByRole, fireEvent, getAllByRole, getByRole, queryByRole, render } from '@testing-library/vue'
import { beforeEach, describe, expect, it } from 'vitest'
import SetupView from './WebInstaller.vue'

import '../../css/guest.css'

const defaultConfig = Object.freeze({
	adminlogin: '',
	adminpass: '',
	dbuser: '',
	dbpass: '',
	dbname: '',
	dbtablespace: '',
	dbhost: '',
	dbtype: '',
	dbsslmode: '',
	dbsslca: '',
	dbsslcert: '',
	dbsslkey: '',
	dbsslcrl: '',
	dbsslnoverify: false,
	databases: {
		sqlite: 'SQLite',
		mysql: 'MySQL/MariaDB',
		pgsql: 'PostgreSQL',
	},
	directory: '',
	hasAutoconfig: false,
	htaccessWorking: true,
	serverRoot: '/var/www/html',
	errors: [],
}) as SetupConfig

const links = {
	adminInstall: 'https://docs.nextcloud.com/server/32/go.php?to=admin-install',
	adminSourceInstall: 'https://docs.nextcloud.com/server/32/go.php?to=admin-source_install',
	adminDBConfiguration: 'https://docs.nextcloud.com/server/32/go.php?to=admin-db-configuration',
} as SetupLinks

describe('Default setup page', () => {
	beforeEach(cleanup)
	beforeEach(() => {
		removeInitialState()
		mockInitialState('core', 'links', links)
	})

	it('Renders default config', async () => {
		mockInitialState('core', 'config', defaultConfig)
		const component = render(SetupView)

		// Single note is the footer help
		expect(component.getAllByRole('note')).toHaveLength(1)
		expect(component.getByRole('note').textContent).toContain('See the documentation')

		// DB radio selectors
		const dbTypes = component.getByRole('group', { name: 'Database type' })
		expect(getAllByRole(dbTypes, 'radio')).toHaveLength(3)
		await expect(findByRole(dbTypes, 'radio', { checked: true })).resolves.not.toThrow()
		await expect(findByRole(dbTypes, 'radio', { name: /MySQL/ })).resolves.not.toThrow()
		await expect(findByRole(dbTypes, 'radio', { name: /PostgreSQL/ })).resolves.not.toThrow()
		await expect(findByRole(dbTypes, 'radio', { name: /SQLite/ })).resolves.not.toThrow()

		// Sqlite warning
		await expect(component.findByText(/SQLite should only be used for minimal and development instances/)).resolves.not.toThrow()

		// admin login, password, data directory
		await expect(component.findByRole('textbox', { name: 'Administration account name' })).resolves.not.toThrow()
		await expect(component.findByLabelText('Administration account password')).resolves.not.toThrow()
		await expect(component.findByRole('textbox', { name: 'Data folder' })).resolves.not.toThrow()

		// Database and storage section is expanded without autoconfig
		const advancedConfig = component.getByText('Storage & database').closest('details')!
		expect(advancedConfig.open).toBe(true)
		expect(advancedConfig.style.display).toBe('')
	})

	it('Updates the password estimate for repeated and non-repeated passwords', async () => {
		mockInitialState('core', 'config', defaultConfig)
		const component = render(SetupView)
		const password = component.getByLabelText('Administration account password')
		const estimate = component.getByText(/Basic estimate only/)
		const note = estimate.closest('.notecard') as HTMLElement

		expect(note.style.display).toBe('none')

		await fireEvent.update(password, 'abcd'.repeat(10))
		expect(note.style.display).not.toBe('none')
		expect(estimate.textContent).toContain('Password is very weak')

		await fireEvent.update(password, 'aB3$dE7!fG9@hJ2#')
		expect(estimate.textContent).toContain('Password is very strong')

		await fireEvent.update(password, '\u{1F600}\u{1F601}\u{1F602}\u{1F603}\u{1F604}\u{1F605}\u{1F606}\u{1F607}')
		expect(estimate.textContent).toContain('Password is weak')

		await fireEvent.update(password, '')
		expect(note.style.display).toBe('none')
	})

	it('Renders single DB sqlite', async () => {
		mockInitialState('core', 'config', {
			...defaultConfig,
			databases: {
				sqlite: 'SQLite',
			},
		})
		const component = render(SetupView)

		const dbTypes = component.getByRole('group', { name: 'Database type' })
		expect(getAllByRole(dbTypes, 'radio', { hidden: true })).toHaveLength(1)
		await expect(findByRole(dbTypes, 'radio', { name: /SQLite/, hidden: true })).resolves.not.toThrow()

		// Two warnings: sqlite and single db support
		await expect(component.findByText(/Only SQLite is available./)).resolves.not.toThrow()
		await expect(component.findByText(/SQLite should only be used for minimal and development instances/)).resolves.not.toThrow()
	})

	it('Renders single DB mysql', async () => {
		mockInitialState('core', 'config', {
			...defaultConfig,
			databases: {
				mysql: 'MySQL/MariaDB',
			},
		})
		const component = render(SetupView)

		const dbTypes = component.getByRole('group', { name: 'Database type' })
		expect(getAllByRole(dbTypes, 'radio', { hidden: true })).toHaveLength(1)
		await expect(findByRole(dbTypes, 'radio', { name: /MySQL/, hidden: true })).resolves.not.toThrow()

		// Single db support warning
		await expect(component.findByText(/Only MySQL.* is available./)).resolves.not.toThrow()

		// No SQLite warning
		expect(component.queryByText(/SQLite should only be used for minimal and development instances/)).toBeNull()

		// database config
		await expect(component.findByRole('textbox', { name: /Database user/ })).resolves.not.toThrow()
		await expect(component.findByRole('textbox', { name: /Database name/ })).resolves.not.toThrow()
		await expect(component.findByRole('textbox', { name: /Database host/ })).resolves.not.toThrow()
		await expect(component.findByLabelText(/Database password/)).resolves.not.toThrow()
	})

	it('Changes fields from sqlite to mysql then oci', async () => {
		mockInitialState('core', 'config', {
			...defaultConfig,
			databases: {
				sqlite: 'SQLite',
				mysql: 'MySQL/MariaDB',
				pgsql: 'PostgreSQL',
				oci: 'Oracle',
			},
		})
		const component = render(SetupView)

		// SQLite selected
		await expect(component.findByRole('radio', { name: /SQLite/, checked: true })).resolves.not.toThrow()

		// 4 db toggles
		const dbTypes = component.getByRole('group', { name: 'Database type' })
		expect(getAllByRole(dbTypes, 'radio')).toHaveLength(4)

		// but no database config fields
		expect(queryByRole(dbTypes, 'group', { name: /Database connection/ })).toBeNull()

		// Change to MySQL
		await fireEvent.click(getByRole(dbTypes, 'radio', { name: /MySQL/, checked: false }))
		expect((getByRole(dbTypes, 'radio', { name: /SQLite/, checked: false }) as HTMLInputElement).checked).toBe(false)
		expect((getByRole(dbTypes, 'radio', { name: /MySQL/, checked: true }) as HTMLInputElement).checked).toBe(true)

		// now the database config fields are visible
		await expect(component.findByRole('group', { name: /Database connection/ })).resolves.not.toThrow()
		// but not the Database tablespace
		expect(component.queryByRole('textbox', { name: /Database tablespace/ })).toBeNull()

		// Change to Oracle
		await fireEvent.click(getByRole(dbTypes, 'radio', { name: /Oracle/, checked: false }))

		// see database config fields are visible and tablespace
		await expect(component.findByRole('textbox', { name: /Database tablespace/ })).resolves.not.toThrow()
		await expect(component.findByRole('group', { name: /Database connection/ })).resolves.not.toThrow()
	})
})

describe('Encrypted database connection', () => {
	beforeEach(cleanup)
	beforeEach(() => {
		removeInitialState()
		mockInitialState('core', 'links', links)
	})

	it.each(['sqlite', 'oci'])('Is not offered for %s', async (dbtype) => {
		mockInitialState('core', 'config', {
			...defaultConfig,
			dbtype,
			databases: { sqlite: 'SQLite', mysql: 'MySQL/MariaDB', pgsql: 'PostgreSQL', oci: 'Oracle' },
		} as SetupConfig)
		const component = render(SetupView)

		await expect(component.findByRole('group', { name: 'Database type' })).resolves.not.toThrow()
		expect(component.queryByText('Encrypted database connection', { selector: 'summary' })).toBeNull()
	})

	it('Offers the PDO options for mysql', async () => {
		mockInitialState('core', 'config', { ...defaultConfig, dbtype: 'mysql' } as SetupConfig)
		const component = render(SetupView)

		await expect(component.findByText('Encrypted database connection', { selector: 'summary' })).resolves.not.toThrow()
		await expect(component.findByRole('textbox', { name: /CA certificate path/ })).resolves.not.toThrow()
		await expect(component.findByRole('textbox', { name: /Client certificate path/ })).resolves.not.toThrow()
		await expect(component.findByRole('textbox', { name: /Client certificate key path/ })).resolves.not.toThrow()
		await expect(component.findByRole('checkbox', { name: /Do not verify that the server certificate/ })).resolves.not.toThrow()

		// Both are PostgreSQL specific
		expect(component.queryByRole('textbox', { name: /Encryption mode/ })).toBeNull()
		expect(component.queryByRole('textbox', { name: /Certificate revocation list path/ })).toBeNull()
	})

	it('Submits the no-verify checkbox by value', async () => {
		mockInitialState('core', 'config', { ...defaultConfig, dbtype: 'mysql' } as SetupConfig)
		const component = render(SetupView)

		// The form is submitted natively, so the checkbox needs a name and a value
		const checkbox = await component.findByRole('checkbox', { name: /Do not verify that the server certificate/ }) as HTMLInputElement
		expect(checkbox.name).toBe('dbsslnoverify')
		expect(checkbox.value).toBe('1')
		expect(checkbox.checked).toBe(false)

		await fireEvent.click(checkbox)
		expect((component.getByRole('checkbox', { name: /Do not verify that the server certificate/ }) as HTMLInputElement).checked).toBe(true)
	})

	it('Offers the libpq parameters for pgsql', async () => {
		mockInitialState('core', 'config', { ...defaultConfig, dbtype: 'pgsql' } as SetupConfig)
		const component = render(SetupView)

		await expect(component.findByRole('textbox', { name: /Encryption mode/ })).resolves.not.toThrow()
		await expect(component.findByRole('textbox', { name: /CA certificate path/ })).resolves.not.toThrow()
		await expect(component.findByRole('textbox', { name: /Client certificate path/ })).resolves.not.toThrow()
		await expect(component.findByRole('textbox', { name: /Client certificate key path/ })).resolves.not.toThrow()
		await expect(component.findByRole('textbox', { name: /Certificate revocation list path/ })).resolves.not.toThrow()

		// MySQL specific
		expect(component.queryByRole('checkbox', { name: /Do not verify that the server certificate/ })).toBeNull()
	})

	it('Renders the submitted values on error', async () => {
		mockInitialState('core', 'config', {
			...defaultConfig,
			dbtype: 'pgsql',
			dbsslmode: 'verify-full',
			dbsslca: '/ca.pem',
		} as SetupConfig)
		const component = render(SetupView)

		expect((await component.findByRole('textbox', { name: /Encryption mode/ }) as HTMLInputElement).value).toBe('verify-full')
		expect((await component.findByRole('textbox', { name: /CA certificate path/ }) as HTMLInputElement).value).toBe('/ca.pem')
	})

	it('Renders the submitted checkbox value on error', async () => {
		mockInitialState('core', 'config', {
			...defaultConfig,
			dbtype: 'mysql',
			// Checkboxes are submitted by value, so the reflected value is a string
			dbsslnoverify: '1',
		} as SetupConfig)
		const component = render(SetupView)

		expect((await component.findByRole('checkbox', { name: /Do not verify that the server certificate/ }) as HTMLInputElement).checked).toBe(true)
	})
})

describe('Setup page with errors and warning', () => {
	beforeEach(cleanup)
	beforeEach(() => {
		removeInitialState()
		mockInitialState('core', 'links', links)
	})

	it('Renders error from backend', async () => {
		mockInitialState('core', 'config', {
			...defaultConfig,
			errors: [
				{
					error: 'Error message',
					hint: 'Error hint',
				},
			],
		})
		const component = render(SetupView)

		// Error message and hint
		await expect(component.findByText('Error message')).resolves.not.toThrow()
		await expect(component.findByText('Error hint')).resolves.not.toThrow()
	})

	it('Renders errors from backend', async () => {
		const config = {
			...defaultConfig,
			errors: [
				'Error message 1',
				{
					error: 'Error message 2',
					hint: 'Error hint',
				},
			],
		}
		mockInitialState('core', 'config', config)
		const component = render(SetupView)

		// Error message and hint
		await expect(component.findByText('Error message 1')).resolves.not.toThrow()
		await expect(component.findByText('Error message 2')).resolves.not.toThrow()
		await expect(component.findByText('Error hint')).resolves.not.toThrow()
	})

	it('Renders all the submitted fields on error', async () => {
		const config = {
			...defaultConfig,
			adminlogin: 'admin',
			adminpass: 'password',
			dbname: 'nextcloud',
			dbtype: 'mysql',
			dbuser: 'nextcloud',
			dbpass: 'password',
			dbhost: 'localhost',
			directory: '/var/www/html/nextcloud',
		} as SetupConfig
		mockInitialState('core', 'config', config)
		const component = render(SetupView)

		await expect(component.findByRole('textbox', { name: 'Data folder' })).resolves.not.toThrow()
		expect((component.getByRole('textbox', { name: 'Data folder' }) as HTMLInputElement).value).toBe('/var/www/html/nextcloud')

		await expect(component.findByRole('textbox', { name: 'Administration account name' })).resolves.not.toThrow()
		expect((component.getByRole('textbox', { name: 'Administration account name' }) as HTMLInputElement).value).toBe('admin')

		await expect(component.findByLabelText('Administration account password')).resolves.not.toThrow()
		expect((component.getByLabelText('Administration account password') as HTMLInputElement).value).toBe('password')

		await expect(component.findByRole('radio', { name: /MySQL/, checked: true, hidden: true })).resolves.not.toThrow()
		await expect(component.findByRole('textbox', { name: 'Database name' })).resolves.not.toThrow()
		expect((component.getByRole('textbox', { name: 'Database name' }) as HTMLInputElement).value).toBe('nextcloud')
		await expect(component.findByRole('textbox', { name: 'Database user' })).resolves.not.toThrow()
		expect((component.getByRole('textbox', { name: 'Database user' }) as HTMLInputElement).value).toBe('nextcloud')
		await expect(component.findByRole('textbox', { name: 'Database host' })).resolves.not.toThrow()
		expect((component.getByRole('textbox', { name: 'Database host' }) as HTMLInputElement).value).toBe('localhost')
		await expect(component.findByLabelText('Database password')).resolves.not.toThrow()
		expect((component.getByLabelText('Database password') as HTMLInputElement).value).toBe('password')
	})

	it('Renders the htaccess warning', async () => {
		const config = {
			...defaultConfig,
			htaccessWorking: false,
		}
		mockInitialState('core', 'config', config)
		const component = render(SetupView)

		await expect(component.findByText('Security warning')).resolves.not.toThrow()
	})
})

describe('Setup page with autoconfig', () => {
	beforeEach(cleanup)
	beforeEach(() => {
		removeInitialState()
		mockInitialState('core', 'links', links)
	})

	it('Renders autoconfig', async () => {
		const config = {
			...defaultConfig,
			hasAutoconfig: true,
			dbname: 'nextcloud',
			dbtype: 'mysql',
			dbuser: 'nextcloud',
			dbpass: 'password',
			dbhost: 'localhost',
			directory: '/var/www/html/nextcloud',
		} as SetupConfig
		mockInitialState('core', 'config', config)
		const component = render(SetupView)

		// Autoconfig info note
		await expect(component.findByText('Autoconfig file detected')).resolves.not.toThrow()

		// Oracle tablespace is hidden
		expect(component.queryByRole('textbox', { name: 'Database tablespace' })).toBeNull()

		// Database and storage section is hidden as already set in autoconfig
		await expect(component.findByText('Storage & database')).resolves.not.toThrow()
		expect(component.getByText('Storage & database').closest('details')!.style.display).toBe('none')
	})
})

/**
 * Remove the mocked initial state
 */
function removeInitialState(): void {
	document.querySelectorAll('input[type="hidden"]').forEach((el) => {
		el.remove()
	})
	// clear the cache
	delete globalThis._nc_initial_state
}

/**
 * Helper to mock an initial state value
 * @param app - The app
 * @param key - The key
 * @param value - The value
 */
function mockInitialState(app: string, key: string, value: unknown): void {
	const el = document.createElement('input')
	el.value = btoa(JSON.stringify(value))
	el.id = `initial-state-${app}-${key}`
	el.type = 'hidden'

	document.head.appendChild(el)
}
