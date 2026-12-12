/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { FilePickerClosed, getFilePickerBuilder, showError } from '@nextcloud/dialogs'
import { cleanup, fireEvent, render, waitFor } from '@testing-library/vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import FilesAppSettingsTemplates from './FilesAppSettingsTemplates.vue'
import { templateDirectory } from '../../store/templateDirectory.ts'

vi.mock('@nextcloud/vue/components/NcAppSettingsSection', async () => {
	const { h } = await import('vue')
	return {
		default: {
			props: ['description'],
			setup: (props, { slots }) => () => h('section', { 'data-description': props.description }, slots.default?.()),
		},
	}
})
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), put: vi.fn(), post: vi.fn(), delete: vi.fn() } }))
vi.mock('@nextcloud/dialogs', () => ({
	FilePickerClosed: class extends Error {},
	getFilePickerBuilder: vi.fn(),
	showError: vi.fn(),
}))

const pickNodes = vi.fn()
const builder = {
	setMultiSelect: vi.fn().mockReturnThis(),
	setMimeTypeFilter: vi.fn().mockReturnThis(),
	allowDirectories: vi.fn().mockReturnThis(),
	setCanPick: vi.fn().mockReturnThis(),
	startAt: vi.fn().mockReturnThis(),
	addButton: vi.fn().mockReturnThis(),
	build: () => ({ pickNodes }),
}

function response(path: string, available = true) {
	return { data: { ocs: { data: { template_path: path, available } } } }
}

async function mount() {
	const component = render(FilesAppSettingsTemplates)
	await waitFor(() => expect(component.getByRole('button', { name: 'Personal template folder' })).not.toBeDisabled())
	return component
}

describe('Personal template folder settings', () => {
	beforeEach(() => {
		cleanup()
		vi.clearAllMocks()
		window.OCP = { Files: { Router: { goToRoute: vi.fn() } } } as unknown as typeof window.OCP
		Object.assign(templateDirectory, { template_path: '', available: false })
		vi.mocked(axios.get).mockResolvedValue(response('/Templates'))
		vi.mocked(getFilePickerBuilder).mockReturnValue(builder as unknown as ReturnType<typeof getFilePickerBuilder>)
		pickNodes.mockResolvedValue([{ path: '/Documents/Templates' }])
	})

	it('loads the current directory and links to it', async () => {
		const component = await mount()
		expect(component.getByText('/Templates')).toBeVisible()
		expect(component.container.querySelector('section')).toHaveAttribute('data-description', expect.stringContaining('personal document templates'))
		expect(component.queryByRole('button', { name: 'Choose folder' })).toBeNull()
		expect(component.queryByRole('button', { name: /Create templates folder/ })).toBeNull()
	})

	it('opens the folder in the Files view and closes the settings', async () => {
		const component = await mount()
		await fireEvent.click(component.getByRole('button', { name: 'Open folder' }))
		expect(window.OCP.Files.Router.goToRoute).toHaveBeenCalledWith(null, { view: 'files' }, { dir: '/Templates' })
		expect(component.emitted('close')).toHaveLength(1)
		expect(pickNodes).not.toHaveBeenCalled()
	})

	it('selects an existing folder without invoking initialization', async () => {
		vi.mocked(axios.put).mockResolvedValue(response('/Documents/Templates'))
		const component = await mount()
		await fireEvent.click(component.getByRole('button', { name: 'Personal template folder' }))
		await waitFor(() => expect(component.getByText('/Documents/Templates')).toBeVisible())
		expect(axios.put).toHaveBeenCalledWith(expect.stringContaining('/templates/path'), { templatePath: '/Documents/Templates' })
		expect(axios.post).not.toHaveBeenCalled()
		expect(builder.setMimeTypeFilter).toHaveBeenCalledWith(['httpd/unix-directory'])
		expect(builder.startAt).toHaveBeenCalledWith('/Templates')
		expect(builder.addButton).toHaveBeenCalledWith(expect.objectContaining({ label: 'Select folder' }))
		const canPick = builder.setCanPick.mock.calls[0][0]
		expect(canPick({ path: '/Documents', permissions: 1 })).toBe(true)
		expect(canPick({ path: '/Documents', permissions: 0 })).toBe(false)
		expect(canPick({ path: '/', permissions: 1 })).toBe(false)
	})

	it('creates a folder with the default templates', async () => {
		vi.mocked(axios.get).mockResolvedValueOnce(response('', false))
		vi.mocked(axios.post).mockResolvedValue({ data: { ocs: { data: { template_path: '/Templates', templates: [] } } } })
		const component = await mount()
		await fireEvent.click(component.getByRole('button', { name: /Create templates folder/ }))
		await waitFor(() => expect(component.getByText('/Templates')).toBeVisible())
		expect(axios.post).toHaveBeenCalledWith(expect.stringContaining('/templates/path'), { templatePath: '/Templates', copySystemTemplates: true })
		expect(component.queryByRole('button', { name: /Create templates folder/ })).toBeNull()
	})

	it('reports a folder that could not be created', async () => {
		vi.mocked(axios.get).mockResolvedValue(response('', false))
		vi.mocked(axios.post).mockResolvedValue({ data: { ocs: { data: { template_path: '', templates: [] } } } })
		const component = await mount()
		await fireEvent.click(component.getByRole('button', { name: /Create templates folder/ }))
		await waitFor(() => expect(showError).toHaveBeenCalledWith('Unable to initialize the templates directory'))
		await waitFor(() => expect(component.getByText('No folder selected')).toBeVisible())
		expect(axios.get).toHaveBeenCalledTimes(2)
	})

	it('clears the preference without deleting files', async () => {
		vi.mocked(axios.put).mockResolvedValue(response('', false))
		const component = await mount()
		await fireEvent.click(component.getByRole('button', { name: 'Clear selection' }))
		await waitFor(() => expect(component.getByText('No folder selected')).toBeVisible())
		expect(axios.put).toHaveBeenCalledWith(expect.any(String), { templatePath: '' })
		expect(axios.delete).not.toHaveBeenCalled()
		expect(pickNodes).not.toHaveBeenCalled()
		expect(component.queryByRole('button', { name: 'Open folder' })).toBeNull()
	})

	it('keeps the old selection when saving fails', async () => {
		vi.mocked(axios.put).mockRejectedValue(new Error('Forbidden'))
		const component = await mount()
		await fireEvent.click(component.getByRole('button', { name: 'Personal template folder' }))
		await waitFor(() => expect(showError).toHaveBeenCalledWith('Unable to update the template folder'))
		expect(component.getByText('/Templates')).toBeVisible()
	})

	it('does not save or show an error when the picker is cancelled', async () => {
		pickNodes.mockRejectedValue(new FilePickerClosed())
		const component = await mount()
		await fireEvent.click(component.getByRole('button', { name: 'Personal template folder' }))
		await waitFor(() => expect(pickNodes).toHaveBeenCalled())
		expect(axios.put).not.toHaveBeenCalled()
		expect(showError).not.toHaveBeenCalled()
	})

	it('reports picker failures', async () => {
		pickNodes.mockRejectedValue(new Error('Picker failed'))
		const component = await mount()
		await fireEvent.click(component.getByRole('button', { name: 'Personal template folder' }))
		await waitFor(() => expect(showError).toHaveBeenCalledWith('Unable to choose a template folder'))
	})

	it('shows unavailable paths and starts the picker at the root', async () => {
		vi.mocked(axios.get).mockResolvedValue(response('/Missing', false))
		pickNodes.mockResolvedValue([])
		const component = await mount()
		expect(component.getByText(/This folder is no longer available/)).toBeVisible()
		expect(component.queryByRole('button', { name: 'Open folder' })).toBeNull()
		await fireEvent.click(component.getByRole('button', { name: 'Personal template folder' }))
		expect(builder.startAt).toHaveBeenCalledWith('/')
		expect(axios.put).not.toHaveBeenCalled()
	})

	it('allows retrying a failed load', async () => {
		vi.mocked(axios.get).mockRejectedValueOnce(new Error('Offline'))
		const component = render(FilesAppSettingsTemplates)
		await waitFor(() => expect(component.getByText('Unable to load the template folder')).toBeVisible())
		expect(component.getByRole('button', { name: 'Personal template folder' })).toBeDisabled()
		await fireEvent.click(component.getByRole('button', { name: 'Retry' }))
		await waitFor(() => expect(component.getByText('/Templates')).toBeVisible())
		expect(component.getByRole('button', { name: 'Personal template folder' })).not.toBeDisabled()
	})
})

describe('Organization template folder settings', () => {
	beforeEach(() => {
		cleanup()
		vi.clearAllMocks()
		vi.mocked(getFilePickerBuilder).mockReturnValue(builder as unknown as ReturnType<typeof getFilePickerBuilder>)
	})

	it('loads the admin setting and explains publication to all users', async () => {
		vi.mocked(axios.get).mockResolvedValue({ data: { ocs: { data: { template_path: '/Team templates', available: true, owner: 'another-admin', owner_display_name: 'Another Admin' } } } })
		const component = render(FilesAppSettingsTemplates, { props: { organization: true } })
		await waitFor(() => expect(component.getByText('/Team templates')).toBeVisible())
		expect(axios.get).toHaveBeenCalledWith(expect.stringContaining('/templates/organization'))
		expect(component.container.querySelector('section')).toHaveAttribute('data-description', expect.stringContaining('every user'))
		expect(component.getByText('Published by Another Admin')).toBeVisible()
		expect(component.queryByRole('button', { name: 'Open folder' })).toBeNull()
	})

	it('explains why organization templates are unavailable with per-user encryption', async () => {
		vi.mocked(axios.get).mockResolvedValue({ data: { ocs: { data: { template_path: '', available: false, owner: '', owner_display_name: '', supported: false } } } })
		const component = render(FilesAppSettingsTemplates, { props: { organization: true } })
		await waitFor(() => expect(component.getByText(/server-side encryption uses per-user keys/)).toBeVisible())
		expect(component.getByRole('button', { name: 'Organization template folder' })).toBeDisabled()
		expect(component.queryByText(/no longer available/)).toBeNull()
	})

	it('allows clearing a deleted organization folder', async () => {
		vi.mocked(axios.get).mockResolvedValue({ data: { ocs: { data: { template_path: '', available: false, owner: 'admin' } } } })
		vi.mocked(axios.put).mockResolvedValue({ data: { ocs: { data: { template_path: '', available: false, owner: '' } } } })
		const component = render(FilesAppSettingsTemplates, { props: { organization: true } })
		await waitFor(() => expect(component.getByRole('button', { name: 'Clear selection' })).not.toBeDisabled())
		await fireEvent.click(component.getByRole('button', { name: 'Clear selection' }))
		await waitFor(() => expect(axios.put).toHaveBeenCalledWith(expect.stringContaining('/templates/organization'), { templatePath: '' }))
		expect(axios.delete).not.toHaveBeenCalled()
	})
})
