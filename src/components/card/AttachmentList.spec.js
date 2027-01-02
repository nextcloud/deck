/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, jest } from '@jest/globals'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'

const mockAttachments = [{
	id: 1,
	cardId: 42,
	name: 'report.pdf',
	deletedAt: 0,
	createdAt: 1700000000,
	extendedData: {
		filesize: 18432,
		hasPreview: false,
		mimetype: 'application/pdf',
		fileid: null,
		info: { filename: 'report', extension: 'pdf' },
		attachmentCreator: { displayName: 'Jane Doe' },
	},
}]

jest.mock('@nextcloud/auth', () => ({ getCurrentUser: jest.fn(() => ({ uid: 'jane' })) }))
jest.mock('@nextcloud/axios', () => ({ post: jest.fn() }), { virtual: true })
jest.mock('@nextcloud/dialogs', () => {
	const picker = {
		setMultiSelect: () => picker,
		setType: () => picker,
		allowDirectories: () => picker,
		build: () => ({ pick: jest.fn() }),
	}
	return { getFilePickerBuilder: jest.fn(() => picker) }
}, { virtual: true })
jest.mock('@nextcloud/files', () => ({ formatFileSize: jest.fn(() => '18 KB') }), { virtual: true })
jest.mock('@nextcloud/initial-state', () => ({
	loadState: jest.fn((app, key, fallback) => key === 'storageStats' ? { quota: -1 } : fallback),
}), { virtual: true })
jest.mock('@nextcloud/router', () => ({
	generateOcsUrl: jest.fn(() => '/ocs'),
	generateRemoteUrl: jest.fn(() => '/remote'),
	generateUrl: jest.fn(() => '/url'),
}), { virtual: true })
jest.mock('@nextcloud/vue', () => {
	const { h } = require('vue')
	const slotStub = {
		render() {
			return h('div', this.$slots.default?.())
		},
	}
	return {
		NcActionButton: slotStub,
		NcActionLink: slotStub,
		NcActions: slotStub,
		NcButton: slotStub,
		useFormatRelativeTime: jest.fn(() => '4 days ago'),
	}
}, { virtual: true })
jest.mock('p-queue', () => ({
	__esModule: true,
	default: class PQueue {
		add(task) {
			return task()
		}
	},
}))
jest.mock('pinia', () => ({
	mapActions: () => ({
		createAttachment: jest.fn(),
		fetchAttachments: jest.fn(),
		unshareAttachment: jest.fn(),
		updateAttachment: jest.fn(),
	}),
	mapState: (store, keys) => {
		const state = {}
		for (const key of keys) {
			if (key === 'attachmentsByCard') {
				state[key] = () => () => mockAttachments
			} else if (key === 'canEdit') {
				state[key] = () => true
			} else if (key === 'currentBoard') {
				state[key] = () => null
			}
		}
		return state
	},
}))
jest.mock('../AttachmentDragAndDrop.vue', () => {
	const { h } = require('vue')
	return {
		__esModule: true,
		default: { render() { return h('div', this.$slots.default?.()) } },
	}
})
jest.mock('../../logger.js', () => ({ __esModule: true, default: { debug: jest.fn(), error: jest.fn() } }))
jest.mock('../../stores/attachment.js', () => ({ useAttachmentStore: jest.fn() }))
jest.mock('../../stores/board.js', () => ({ useBoardStore: jest.fn() }))
jest.mock('../../stores/settings.js', () => ({ useSettingsStore: jest.fn() }))

async function renderAttachmentList() {
	globalThis.t = (app, text) => text
	globalThis.OC = { MimeType: { getIconUrl: jest.fn(() => '/icon.svg') } }
	const AttachmentList = require('./AttachmentList.vue').default
	const app = createSSRApp(AttachmentList, { cardId: 42 })
	app.config.globalProperties.t = (app, text) => text
	return renderToString(app)
}

describe('AttachmentList metadata', () => {
	it('separates file size, date and uploader name', async () => {
		const html = await renderAttachmentList()
		const metadata = html.match(/<div class="attachment-meta">([\s\S]*?)<\/div>/)
		expect(metadata).not.toBeNull()
		const parts = [...metadata[1].matchAll(/<span[^>]*>(.*?)<\/span>/g)].map((match) => match[1])
		expect(parts).toEqual([
			'18 KB',
			'·',
			'4 days ago',
			'·',
			'Jane Doe',
		])
	})
})
