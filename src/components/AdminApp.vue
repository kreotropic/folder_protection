<template>
	<div class="fp-admin">
		<PausedDeletionsBanner ref="banner" :trips="guardTrips" @released="onReleased" />

		<FpTabs
			ref="tabs"
			id-prefix="fp"
			:tabs="tabs"
			:selected="currentTab"
			:aria-label="t('folder_protection', 'Folder protection')"
			@select="selectTab" />

		<!-- Tab: protected folders -->
		<section
			v-show="currentTab === 'folders'"
			id="fp-panel-folders"
			role="tabpanel"
			aria-labelledby="fp-tab-folders"
			class="fp-panel">
			<div class="fp-toolbar">
				<div class="fp-toolbar__search" role="search">
					<NcTextField
						ref="search"
						v-model="search"
						:label="t('folder_protection', 'Search by name, path or reason')"
						:show-trailing-button="search !== ''"
						trailing-button-icon="close"
						:trailing-button-label="t('folder_protection', 'Clear search')"
						@trailing-button-click="clearSearch">
						<template #icon>
							<NcIconSvgWrapper :path="mdiMagnify" :size="20" />
						</template>
					</NcTextField>
				</div>
				<NcButton variant="primary" @click="showAddModal = true">
					<template #icon>
						<NcIconSvgWrapper :path="mdiPlus" :size="20" />
					</template>
					{{ t('folder_protection', 'Add protection') }}
				</NcButton>
			</div>

			<p class="hidden-visually" aria-live="polite">
				{{ searchStatus }}
			</p>

			<NcLoadingIcon
				v-if="loading"
				class="fp-loading"
				:size="32"
				:name="t('folder_protection', 'Loading protected folders…')" />

			<NcEmptyContent
				v-else-if="rows.length === 0"
				:name="t('folder_protection', 'No protected folders')"
				:description="t('folder_protection', 'Add folders to protect them from being moved, copied, or deleted.')">
				<template #icon>
					<NcIconSvgWrapper :path="mdiFolderLockOutline" />
				</template>
			</NcEmptyContent>

			<NcEmptyContent
				v-else-if="filteredRows.length === 0"
				:name="t('folder_protection', 'No protected folder matches your search')"
				:description="t('folder_protection', 'Try another name, path or reason.')">
				<template #icon>
					<NcIconSvgWrapper :path="mdiMagnify" />
				</template>
				<template #action>
					<NcButton @click="clearSearch">
						{{ t('folder_protection', 'Clear search') }}
					</NcButton>
				</template>
			</NcEmptyContent>

			<ul v-else class="fp-folders">
				<li v-for="row in filteredRows" :key="row.folder.id" class="fp-folder">
					<ProtectedFolderIcon />

					<div class="fp-folder__body">
						<div class="fp-folder__title">
							<span class="fp-folder__name">{{ row.name }}</span>
							<span v-if="row.isGroupFolder" class="fp-folder__badge">
								{{ t('folder_protection', 'Team folder') }}
							</span>
						</div>

						<form
							v-if="editingFolderId === row.folder.id"
							class="fp-folder__edit"
							@submit.prevent="saveEdit(row.folder)">
							<NcTextArea
								ref="reasonInput"
								v-model="editingReason"
								:label="t('folder_protection', 'Reason (optional)')"
								:placeholder="t('folder_protection', 'Why is this folder protected?')"
								resize="vertical"
								rows="3"
								@keydown.esc.stop="cancelEdit" />
							<div class="fp-folder__edit-actions">
								<NcButton @click="cancelEdit">
									{{ t('folder_protection', 'Cancel') }}
								</NcButton>
								<NcButton type="submit" variant="primary" :disabled="savingEdit">
									{{ savingEdit ? t('folder_protection', 'Saving…') : t('folder_protection', 'Save') }}
								</NcButton>
							</div>
						</form>
						<!-- v-text: pre-line would also show the template's own line breaks -->
						<p v-else-if="row.folder.reason" class="fp-folder__reason" v-text="row.folder.reason" />

						<p class="fp-folder__meta">
							<code class="fp-folder__path">{{ row.folder.path }}</code>
							<template v-if="row.created">
								<span aria-hidden="true"> · </span>
								<span>{{ row.created }}</span>
							</template>
						</p>
					</div>

					<div class="fp-folder__actions">
						<NcButton
							:id="`fp-edit-${row.folder.id}`"
							variant="tertiary"
							:aria-label="row.editLabel"
							:title="t('folder_protection', 'Edit reason')"
							@click="startEdit(row.folder)">
							<template #icon>
								<NcIconSvgWrapper :path="mdiPencilOutline" :size="20" />
							</template>
						</NcButton>
						<NcButton
							variant="tertiary"
							:aria-label="row.removeLabel"
							:title="t('folder_protection', 'Remove protection')"
							@click="removingRow = row">
							<template #icon>
								<NcIconSvgWrapper :path="mdiLockOpenVariantOutline" :size="20" />
							</template>
						</NcButton>
					</div>
				</li>
			</ul>
		</section>

		<!-- Tab: settings -->
		<section
			v-show="currentTab === 'settings'"
			id="fp-panel-settings"
			role="tabpanel"
			aria-labelledby="fp-tab-settings"
			class="fp-panel">
			<DisplaySettings />
			<GuardSettings :settings="guardSettings" @saved="guardSettings = $event" />
		</section>

		<AddProtectionModal
			v-if="showAddModal"
			@changed="loadFolders"
			@close="showAddModal = false" />

		<RemoveProtectionDialog
			v-if="removingRow"
			:name="removingRow.name"
			:remove="removeProtection"
			@close="onRemoveDialogClosed" />
	</div>
</template>

<script>
import { mdiFolderLockOutline, mdiLockOpenVariantOutline, mdiMagnify, mdiPencilOutline, mdiPlus } from '@mdi/js'
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AddProtectionModal from './AddProtectionModal.vue'
import DisplaySettings from './DisplaySettings.vue'
import FpTabs from './FpTabs.vue'
import GuardSettings from './GuardSettings.vue'
import PausedDeletionsBanner from './PausedDeletionsBanner.vue'
import ProtectedFolderIcon from './ProtectedFolderIcon.vue'
import RemoveProtectionDialog from './RemoveProtectionDialog.vue'
import { formatDateTime, n, protectionErrorMessage, t } from '../l10n.js'

// Page tabs, in display order. The active one is kept in the URL hash (#folders,
// #settings): slash-free on purpose, Nextcloud settings pages revert "#/..." hashes.
const TABS = ['folders', 'settings']
const DEFAULT_TAB = 'folders'

// Team folders are stored as /__groupfolders/<id>, optionally with a subfolder.
const GROUP_FOLDER_PATH = /^\/__groupfolders\/\d+(\/.*)?$/

/**
 * The tab named by the URL hash, or the default one when the hash is not a tab.
 *
 * @return {string}
 */
function tabFromHash() {
	const id = window.location.hash.replace(/^#/, '')
	return TABS.includes(id) ? id : DEFAULT_TAB
}

/**
 * Lower case without accents, so that "acao" finds "Ação".
 *
 * @param {string|null} text the text to normalize
 * @return {string}
 */
function normalize(text) {
	return (text || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLocaleLowerCase()
}

/**
 * Name shown on a card: the Team folder name for a Team folder root, else the last
 * path segment.
 *
 * @param {object} folder a folder from GET /api/list
 * @return {string}
 */
function folderName(folder) {
	const match = folder.path.match(GROUP_FOLDER_PATH)
	if (match && !match[1]) {
		return folder.mountPoint || folder.path
	}
	const segments = folder.path.split('/').filter(Boolean)
	return segments[segments.length - 1] || folder.path
}

/**
 * "Protected by X on <date>", with whatever of the two is known.
 *
 * @param {object} folder a folder from GET /api/list
 * @return {string}
 */
function createdLabel(folder) {
	const date = folder.created_at ? formatDateTime(folder.created_at) : null
	if (folder.created_by && date) {
		return t('folder_protection', 'Protected by {user} on {date}', { user: folder.created_by, date })
	}
	if (date) {
		return t('folder_protection', 'Protected on {date}', { date })
	}
	if (folder.created_by) {
		return t('folder_protection', 'Protected by {user}', { user: folder.created_by })
	}
	return ''
}

export default {
	name: 'AdminApp',

	components: {
		AddProtectionModal,
		DisplaySettings,
		FpTabs,
		GuardSettings,
		NcButton,
		NcEmptyContent,
		NcIconSvgWrapper,
		NcLoadingIcon,
		NcTextArea,
		NcTextField,
		PausedDeletionsBanner,
		ProtectedFolderIcon,
		RemoveProtectionDialog,
	},

	setup() {
		return { mdiFolderLockOutline, mdiLockOpenVariantOutline, mdiMagnify, mdiPencilOutline, mdiPlus }
	},

	data() {
		return {
			currentTab: tabFromHash(),
			search: '',

			folders: [],
			loading: true,

			// Mass deletion guard (GET /api/guard): settings for the Settings tab, active
			// trips for the banner above the tabs.
			guardSettings: null,
			guardTrips: [],

			showAddModal: false,
			removingRow: null,

			// Inline reason edit
			editingFolderId: null,
			editingReason: '',
			savingEdit: false,
		}
	},

	computed: {
		tabs() {
			return [
				{ id: 'folders', label: t('folder_protection', 'Protected folders'), count: this.loading ? null : this.folders.length },
				{ id: 'settings', label: t('folder_protection', 'Settings') },
			]
		},

		rows() {
			return this.folders.map((folder) => {
				const name = folderName(folder)
				return {
					folder,
					name,
					isGroupFolder: GROUP_FOLDER_PATH.test(folder.path),
					created: createdLabel(folder),
					editLabel: t('folder_protection', 'Edit reason for "{name}"', { name }),
					removeLabel: t('folder_protection', 'Remove protection from "{name}"', { name }),
				}
			})
		},

		filteredRows() {
			const query = normalize(this.search.trim())
			if (query === '') {
				return this.rows
			}
			return this.rows.filter(({ folder, name }) => [name, folder.path, folder.mountPoint, folder.reason]
				.some((text) => normalize(text).includes(query)))
		},

		/** Read out by screen readers while a search is active. */
		searchStatus() {
			if (this.loading || this.search.trim() === '') {
				return ''
			}
			return n('folder_protection', '%n protected folder found', '%n protected folders found', this.filteredRows.length)
		},
	},

	mounted() {
		window.addEventListener('hashchange', this.onHashChange)
		this.loadFolders()
		this.loadGuard()
	},

	beforeDestroy() {
		window.removeEventListener('hashchange', this.onHashChange)
	},

	methods: {
		t,

		// ---------------------------------------------------------------------
		// Tabs
		// ---------------------------------------------------------------------

		selectTab(id) {
			this.currentTab = id
			if (window.location.hash !== `#${id}`) {
				// New history entry, so back/forward move between tabs (see onHashChange).
				window.location.hash = id
			}
		},

		onHashChange() {
			this.currentTab = tabFromHash()
		},

		// ---------------------------------------------------------------------
		// Loading
		// ---------------------------------------------------------------------

		async loadFolders() {
			this.loading = this.folders.length === 0
			try {
				const response = await axios.get(generateUrl('/apps/folder_protection/api/list'))
				if (response.data.success) {
					this.folders = response.data.folders
				}
			} catch {
				showError(t('folder_protection', 'Failed to load protected folders'))
			} finally {
				this.loading = false
			}
		},

		/**
		 * @param {boolean} tripsOnly keep the settings as they are (after a release)
		 */
		async loadGuard(tripsOnly = false) {
			try {
				const { data } = await axios.get(generateUrl('/apps/folder_protection/api/guard'))
				if (!tripsOnly) {
					this.guardSettings = data.settings
				}
				this.guardTrips = data.trips
			} catch {
				showError(t('folder_protection', 'Failed to load the mass deletion guard'))
			}
		},

		async onReleased() {
			await this.loadGuard(true)
			await this.$nextTick()
			// The button that was clicked is gone: move focus to the next one, or to the tabs.
			if (!this.$refs.banner.focusFirst()) {
				this.$refs.tabs.focus(this.currentTab)
			}
		},

		// ---------------------------------------------------------------------
		// Search
		// ---------------------------------------------------------------------

		clearSearch() {
			this.search = ''
			this.$refs.search.focus()
		},

		// ---------------------------------------------------------------------
		// Card actions
		// ---------------------------------------------------------------------

		async startEdit(folder) {
			this.editingFolderId = folder.id
			this.editingReason = folder.reason || ''
			await this.$nextTick()
			this.$refs.reasonInput?.[0]?.focus()
		},

		async cancelEdit() {
			const id = this.editingFolderId
			this.editingFolderId = null
			this.editingReason = ''
			await this.$nextTick()
			document.getElementById(`fp-edit-${id}`)?.focus()
		},

		async saveEdit(folder) {
			this.savingEdit = true
			try {
				const response = await axios.post(generateUrl('/apps/folder_protection/api/update-reason'), {
					id: folder.id,
					reason: this.editingReason || null,
				})
				if (!response.data.success) {
					throw new Error(response.data.message)
				}
				showSuccess(t('folder_protection', 'Reason updated'))
				await this.loadFolders()
				await this.cancelEdit()
			} catch (error) {
				showError(protectionErrorMessage(error, t('folder_protection', 'Failed to update reason')))
				if (error.response?.status === 404) {
					await this.loadFolders()
				}
			} finally {
				this.savingEdit = false
			}
		},

		/**
		 * Callback of the remove dialog.
		 *
		 * @return {Promise<boolean>} whether the protection was removed
		 */
		async removeProtection() {
			try {
				const response = await axios.post(generateUrl('/apps/folder_protection/api/unprotect'), { id: this.removingRow.folder.id })
				if (!response.data.success) {
					throw new Error(response.data.message)
				}
				showSuccess(t('folder_protection', 'Protection removed'))
				await this.loadFolders()
				return true
			} catch (error) {
				showError(protectionErrorMessage(error, t('folder_protection', 'Failed to remove protection')))
				if (error.response?.status === 404) {
					await this.loadFolders()
					return true
				}
				return false
			}
		},

		onRemoveDialogClosed(removed) {
			this.removingRow = null
			if (removed) {
				// The card is gone; the search field is the nearest stable place for focus.
				this.$nextTick(() => this.$refs.search.focus())
			}
		},
	},
}
</script>

<style scoped>
.fp-admin {
	/* Every control on this page is at least 44px high (Nextcloud's default is 34px). */
	--default-clickable-area: 44px;
	/* NcInputField keeps 2px around the input for its focus ring: 48px gives a 44px field. */
	--fp-input-clickable-area: 48px;
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 4);
	max-width: 900px;
}

.fp-panel {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 4);
}

/* Protected folders tab */
.fp-toolbar {
	display: flex;
	align-items: flex-end;
	gap: calc(var(--default-grid-baseline) * 3);
}

.fp-toolbar__search {
	--default-clickable-area: var(--fp-input-clickable-area);
	flex: 1;
	min-width: 0;
}

/* The field's box ends 2px above its wrapper (focus ring room): line the button up with it. */
.fp-toolbar > .button-vue {
	margin-bottom: 2px;
}

.fp-loading {
	margin: calc(var(--default-grid-baseline) * 10) 0;
}

.fp-folders {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
}

.fp-folder {
	display: flex;
	align-items: flex-start;
	gap: calc(var(--default-grid-baseline) * 3);
	padding: calc(var(--default-grid-baseline) * 3) calc(var(--default-grid-baseline) * 4);
	border-radius: var(--border-radius-large);
	background: var(--color-background-hover);
}

.fp-folder__body {
	display: flex;
	flex: 1;
	flex-direction: column;
	gap: 2px;
	min-width: 0;
}

.fp-folder__title {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
}

.fp-folder__name {
	font-weight: bold;
	overflow-wrap: anywhere;
}

.fp-folder__badge {
	padding: 0 calc(var(--default-grid-baseline) * 2);
	border-radius: var(--border-radius-pill);
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	font-size: var(--font-size-small, 13px);
	line-height: 1.6;
}

.fp-folder__reason {
	margin: 0;
	white-space: pre-line;
	color: var(--color-main-text);
	overflow-wrap: anywhere;
}

.fp-folder__meta {
	margin: 0;
	color: var(--color-text-maxcontrast);
	font-size: var(--font-size-small, 13px);
	overflow-wrap: anywhere;
}

.fp-folder__path {
	font-family: var(--font-face-monospace, monospace);
}

.fp-folder__actions {
	display: flex;
	flex-shrink: 0;
	gap: var(--default-grid-baseline);
}

.fp-folder__edit {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	margin: var(--default-grid-baseline) 0;
}

.fp-folder__edit-actions {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 2);
}

@media (max-width: 600px) {
	.fp-toolbar {
		flex-direction: column;
		align-items: stretch;
	}
}
</style>
