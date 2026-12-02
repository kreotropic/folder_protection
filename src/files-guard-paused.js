// While the mass deletion guard has paused a user's deletions in a protected folder,
// the server takes the delete permission away from its content for that user, so the
// Files app drops its Delete action without a word. This puts an action in its place,
// in the row menu and in the selection bar, that says why and until when.
//
// Driven by `nc:deletion-paused-until` (ProtectionPropertyPlugin), fetched in the
// listing's own PROPFIND like the lock badge in files-list-lock-badge.js.

import { mdiDeleteClockOutline } from '@mdi/js'
import { showWarning } from '@nextcloud/dialogs'
import { registerFileAction } from '@nextcloud/files'
import { registerDavProperty } from '@nextcloud/files/dav'
import { formatDateTime, t } from './l10n.js'

registerDavProperty('nc:deletion-paused-until')

/**
 * When the pause on deleting this node ends, or 0 when it is not paused. Checked
 * against the clock too: the listing may be older than the pause.
 *
 * @param {object} node a Files app node
 * @return {number} Unix time in seconds
 */
function pausedUntil(node) {
	const until = Number(node?.attributes?.['deletion-paused-until'] || 0)
	return until > Date.now() / 1000 ? until : 0
}

/**
 * The explanation, for the latest end among the selected nodes.
 *
 * @param {object[]} nodes Files app nodes
 * @return {string}
 */
function message(nodes) {
	const until = Math.max(...nodes.map(pausedUntil))
	return t('folder_protection', 'Deleting here is paused until {date} because many items were deleted in a short time. An administrator can release it sooner.', {
		date: formatDateTime(until),
	})
}

registerFileAction({
	id: 'folder-protection-deletion-paused',
	displayName: () => t('folder_protection', 'Deletion paused'),
	title: ({ nodes }) => message(nodes),
	iconSvgInline: () => `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="${mdiDeleteClockOutline}"/></svg>`,
	enabled({ nodes }) {
		return nodes.length > 0 && nodes.some((node) => pausedUntil(node) > 0)
	},
	async exec({ nodes }) {
		showWarning(message(nodes), { timeout: 10000 })
		return null
	},
	async execBatch({ nodes }) {
		showWarning(message(nodes.filter((node) => pausedUntil(node) > 0)), { timeout: 10000 })
		return nodes.map(() => null)
	},
	// Right after where Delete would be (order 100 in the Files app).
	order: 101,
})
