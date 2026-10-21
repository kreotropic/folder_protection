<template>
	<NcModal
		class="fp-add-modal"
		size="normal"
		label-id="fp-add-title"
		@close="$emit('close')">
		<div class="fp-add">
			<h2 id="fp-add-title" class="fp-add__title">
				{{ t('folder_protection', 'Add folder protection') }}
			</h2>

			<!-- Picker mode: the folder tree takes the whole modal -->
			<FolderPicker
				v-if="pickerMode"
				:submitting="submitting"
				@done="onPickerDone"
				@cancel="pickerMode = false" />

			<NcLoadingIcon
				v-else-if="loadingGroupFolders && !loaded"
				class="fp-add__loading"
				:name="t('folder_protection', 'Loading team folders…')" />

			<template v-else>
				<FpTabs
					v-if="groupFoldersAvailable"
					id-prefix="fp-add"
					:tabs="tabs"
					:selected="tab"
					:aria-label="t('folder_protection', 'Add folder protection')"
					@select="tab = $event" />

				<!-- Tab: Team folders -->
				<section
					v-if="groupFoldersAvailable && tab === 'groupfolders'"
					id="fp-add-panel-groupfolders"
					role="tabpanel"
					aria-labelledby="fp-add-tab-groupfolders"
					class="fp-add__panel">
					<NcEmptyContent
						v-if="groupFolders.length === 0"
						:name="t('folder_protection', 'No team folders found.')">
						<template #icon>
							<NcIconSvgWrapper :path="mdiFolderAccountOutline" />
						</template>
					</NcEmptyContent>

					<ul v-else class="fp-gf-list">
						<li v-for="gf in groupFolders" :key="gf.id" class="fp-gf">
							<div class="fp-gf__info">
								<span :id="`fp-gf-name-${gf.id}`" class="fp-gf__name">{{ gf.mountPoint }}</span>
								<code class="fp-gf__path">{{ gf.path }}</code>
								<span v-if="gf.protected && gf.reason" class="fp-gf__reason">{{ gf.reason }}</span>
								<p v-if="gf.partialProtection" class="fp-gf__partial">
									{{ t('folder_protection', 'Protected through the custom path {path}, which only blocks creating a folder with that name: the team folder itself can still be deleted or moved. Remove this protection and protect the team folder from this list.', { path: gf.protectionPath || '/files/' + gf.mountPoint }) }}
								</p>
							</div>
							<div class="fp-gf__actions">
								<span v-if="gf.partialProtection" class="fp-gf__status fp-gf__status--partial">
									<NcIconSvgWrapper :path="mdiAlertOutline" :size="16" />
									{{ t('folder_protection', 'Partial') }}
								</span>
								<span v-else-if="gf.protected" class="fp-gf__status">
									<NcIconSvgWrapper :svg="lockIconSvg" :size="16" />
									{{ t('folder_protection', 'Protected') }}
								</span>
								<NcButton
									v-if="gf.protected"
									:aria-describedby="`fp-gf-name-${gf.id}`"
									@click="removing = gf">
									<template #icon>
										<NcIconSvgWrapper :path="mdiLockOpenVariantOutline" :size="20" />
									</template>
									{{ t('folder_protection', 'Remove protection') }}
								</NcButton>
								<NcButton
									v-else
									variant="primary"
									:aria-describedby="`fp-gf-name-${gf.id}`"
									@click="openReasonDialog(gf)">
									<template #icon>
										<NcIconSvgWrapper :svg="lockIconSvg" :size="20" />
									</template>
									{{ t('folder_protection', 'Protect') }}
								</NcButton>
							</div>
						</li>
					</ul>

					<div class="fp-add__actions">
						<NcButton @click="$emit('close')">
							{{ t('folder_protection', 'Close') }}
						</NcButton>
					</div>
				</section>

				<!-- Tab: custom path (the only content without Team folders) -->
				<section
					v-else
					:id="groupFoldersAvailable ? 'fp-add-panel-custom' : null"
					:role="groupFoldersAvailable ? 'tabpanel' : null"
					:aria-labelledby="groupFoldersAvailable ? 'fp-add-tab-custom' : null"
					class="fp-add__panel">
					<form class="fp-add__form" @submit.prevent="addProtection">
						<div class="fp-add__field">
							<label for="fp-add-path" class="fp-add__label">{{ t('folder_protection', 'Folder path') }}</label>
							<div class="fp-add__path-row">
								<div ref="pathBox" class="fp-add__path" :style="{ '--fp-prefix-width': `${prefixWidth}px` }">
									<NcTextField
										id="fp-add-path"
										v-model="folderName"
										label-outside
										required
										input-class="fp-add__path-input"
										:placeholder="t('folder_protection', 'folder or folder/sub/target')"
										:success="existsResult === true && !matchingGroupFolder"
										:error="pathError !== null"
										:helper-text="pathHelper"
										aria-describedby="fp-add-path-prefix" />
									<span
										id="fp-add-path-prefix"
										ref="prefix"
										class="fp-add__prefix"
										:style="prefixStyle">/files/</span>
								</div>
								<NcButton
									:aria-label="t('folder_protection', 'Browse folders')"
									:title="t('folder_protection', 'Browse folders')"
									@click="pickerMode = true">
									<template #icon>
										<NcIconSvgWrapper :path="mdiFolderSearchOutline" />
									</template>
								</NcButton>
							</div>
						</div>

						<NcNoteCard
							v-if="matchingGroupFolder"
							type="warning"
							:text="groupFolderWarning" />

						<NcTextArea
							v-model="reason"
							:label="t('folder_protection', 'Reason (optional)')"
							:placeholder="t('folder_protection', 'Why is this folder protected?')"
							resize="vertical"
							rows="3" />

						<NcNoteCard v-if="error" type="error" :text="error" />

						<div class="fp-add__actions">
							<NcButton @click="$emit('close')">
								{{ t('folder_protection', 'Cancel') }}
							</NcButton>
							<NcButton type="submit" variant="primary" :disabled="!canSubmit">
								{{ submitting ? t('folder_protection', 'Adding…') : t('folder_protection', 'Add protection') }}
							</NcButton>
						</div>
					</form>
				</section>
			</template>
		</div>

		<!-- Reason for a Team folder -->
		<NcDialog
			v-if="pendingGroupFolder"
			class="fp-dialog"
			:name="protectDialogName"
			:buttons="protectButtons"
			size="small"
			@update:open="onReasonDialogOpen">
			<NcTextArea
				v-model="pendingReason"
				:label="t('folder_protection', 'Reason (optional)')"
				:placeholder="t('folder_protection', 'Why is this folder protected?')"
				resize="vertical"
				rows="3" />
		</NcDialog>

		<RemoveProtectionDialog
			v-if="removing"
			:name="removing.mountPoint"
			:remove="unprotectRemoving"
			@close="removing = null" />
	</NcModal>
</template>

<script>
import { mdiAlertOutline, mdiFolderAccountOutline, mdiFolderSearchOutline, mdiLockOpenVariantOutline } from '@mdi/js'
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcModal from '@nextcloud/vue/components/NcModal'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import FolderPicker from './FolderPicker.vue'
import FpTabs from './FpTabs.vue'
import RemoveProtectionDialog from './RemoveProtectionDialog.vue'
import { n, protectionErrorMessage, t } from '../l10n.js'
import { LOCK_SVG } from '../lock-icon.js'

const PROTECT_URL = '/apps/folder_protection/api/protect'

/**
 * "Add Folder Protection": protect a Team folder, a path typed by hand, or several
 * folders picked from a tree. Mount it with v-if; it opens at once.
 */
export default {
	name: 'AddProtectionModal',

	components: {
		FolderPicker,
		FpTabs,
		NcButton,
		NcDialog,
		NcEmptyContent,
		NcIconSvgWrapper,
		NcLoadingIcon,
		NcModal,
		NcNoteCard,
		NcTextArea,
		NcTextField,
		RemoveProtectionDialog,
	},

	emits: [
		/** The modal wants to close */
		'close',
		/** A protection was added or removed: reload the list */
		'changed',
	],

	setup() {
		return { mdiAlertOutline, mdiFolderAccountOutline, mdiFolderSearchOutline, mdiLockOpenVariantOutline }
	},

	data() {
		return {
			lockIconSvg: LOCK_SVG,
			tab: 'groupfolders',
			pickerMode: false,
			submitting: false,
			error: null,

			// Team folders
			groupFolders: [],
			groupFoldersAvailable: false,
			loadingGroupFolders: false,
			loaded: false,
			pendingGroupFolder: null,
			pendingReason: '',
			removing: null,

			// Custom path
			folderName: '',
			reason: '',
			existsChecking: false,
			existsResult: null, // null=unchecked, true=exists, false=not found, 'file'=is a file
			existsDebounce: null,
			prefixWidth: 0,
			prefixStyle: {},
		}
	},

	computed: {
		/** The custom path form is on screen (it holds the "/files/" prefix). */
		showsPathField() {
			return this.loaded && !this.pickerMode && (!this.groupFoldersAvailable || this.tab === 'custom')
		},

		tabs() {
			return [
				{ id: 'groupfolders', label: t('folder_protection', 'Team folders') },
				{ id: 'custom', label: t('folder_protection', 'Custom path') },
			]
		},

		/** Full path as stored by the server */
		fullPath() {
			return '/files/' + this.folderName.trim().replace(/^\/+/, '')
		},

		pathError() {
			if (this.existsResult === false) {
				return t('folder_protection', 'Folder not found. Create it first or check the path.')
			}
			if (this.existsResult === 'file') {
				return t('folder_protection', 'This path points to a file, not a folder.')
			}
			return null
		},

		pathHelper() {
			if (this.pathError) {
				return this.pathError
			}
			if (this.existsResult === true && !this.matchingGroupFolder) {
				return t('folder_protection', 'Folder found')
			}
			return t('folder_protection', 'Full path will be: /files/{name}', { name: this.folderName.trim() || 'folder/sub/target' })
		},

		matchingGroupFolder() {
			if (!this.groupFoldersAvailable || !this.folderName) {
				return null
			}
			// Only when the whole path IS a Team folder root, not a subfolder within one
			const name = this.folderName.trim().replace(/^\/+|\/+$/g, '')
			return this.groupFolders.find((gf) => gf.mountPoint === name) || null
		},

		groupFolderWarning() {
			return t('folder_protection', '"{name}" is a team folder. Protect it from the Team folders tab: a custom path only blocks creating a folder with that name, the team folder itself could still be deleted or moved.', { name: this.folderName.trim() })
		},

		canSubmit() {
			// null = still checking or not checked: allow, the server checks again
			return !this.submitting
				&& this.folderName.trim() !== ''
				&& !this.matchingGroupFolder
				&& this.existsResult !== false
				&& this.existsResult !== 'file'
		},

		protectDialogName() {
			return t('folder_protection', 'Protect "{name}"?', { name: this.pendingGroupFolder?.mountPoint })
		},

		protectButtons() {
			return [
				{
					label: t('folder_protection', 'Cancel'),
				},
				{
					label: t('folder_protection', 'Protect'),
					type: 'primary',
					callback: () => this.protectPendingGroupFolder(),
				},
			]
		},
	},

	watch: {
		showsPathField(shown) {
			if (shown) {
				this.$nextTick(() => this.fitPrefix())
			}
		},

		folderName(value) {
			this.existsResult = null
			this.error = null
			window.clearTimeout(this.existsDebounce)
			if (value.trim()) {
				this.existsDebounce = window.setTimeout(() => this.checkFolderExists(), 500)
			}
		},
	},

	mounted() {
		this.loadGroupFolders()
	},

	beforeDestroy() {
		window.clearTimeout(this.existsDebounce)
	},

	methods: {
		t,

		/**
		 * Lay the "/files/" prefix over the input's own box and text start, and start
		 * the typed text right after it. Measured, not hard-coded: the input size and
		 * the width of "/files/" depend on the Nextcloud version and the system font.
		 */
		fitPrefix() {
			const box = this.$refs.pathBox
			const prefix = this.$refs.prefix
			const input = box?.querySelector('input')
			if (!input || !prefix) {
				return
			}
			// Layout offsets, not getBoundingClientRect(): the modal is still running its
			// opening animation (a transform) when the field first appears.
			let top = 0
			let left = 0
			for (let el = input; el && el !== box; el = el.offsetParent) {
				top += el.offsetTop
				left += el.offsetLeft
			}
			const textStart = parseFloat(getComputedStyle(input).getPropertyValue('--input-padding-start')) || 0
			const rtl = getComputedStyle(box).direction === 'rtl'
			const start = rtl ? box.offsetWidth - left - input.offsetWidth : left
			this.prefixStyle = {
				top: `${top}px`,
				height: `${input.offsetHeight}px`,
				insetInlineStart: `${start + textStart}px`,
			}
			this.prefixWidth = prefix.offsetWidth
		},

		async loadGroupFolders() {
			this.loadingGroupFolders = true
			try {
				const { data } = await axios.get(generateUrl('/apps/folder_protection/api/groupfolders'))
				this.groupFoldersAvailable = data.available
				this.groupFolders = data.folders || []
			} catch {
				this.groupFoldersAvailable = false
			} finally {
				if (!this.groupFoldersAvailable) {
					this.tab = 'custom'
				}
				this.loadingGroupFolders = false
				this.loaded = true
			}
		},

		async checkFolderExists() {
			const path = this.fullPath
			this.existsChecking = true
			try {
				const { data } = await axios.get(generateUrl('/apps/folder_protection/api/exists'), { params: { path } })
				if (path !== this.fullPath) {
					return // the user kept typing
				}
				if (data.exists === null) {
					this.existsResult = null // could not tell: do not block
				} else if (data.exists && data.isFile) {
					this.existsResult = 'file'
				} else {
					this.existsResult = !!data.exists
				}
			} catch {
				this.existsResult = null
			} finally {
				this.existsChecking = false
			}
		},

		async addProtection() {
			if (!this.canSubmit) {
				return
			}
			this.submitting = true
			this.error = null
			try {
				const { data } = await axios.post(generateUrl(PROTECT_URL), { path: this.fullPath, reason: this.reason })
				if (!data.success) {
					throw new Error(data.message)
				}
				showSuccess(n('folder_protection', '%n folder protected', '%n folders protected', 1))
				this.$emit('changed')
				this.$emit('close')
			} catch (error) {
				this.error = protectionErrorMessage(error, t('folder_protection', 'Failed to protect folder'))
			} finally {
				this.submitting = false
			}
		},

		async onPickerDone({ paths, reason }) {
			this.submitting = true
			let done = 0
			let failed = 0
			// One request per folder: a folder that fails does not stop the others.
			for (const path of paths) {
				try {
					await axios.post(generateUrl(PROTECT_URL), { path, reason })
					done++
				} catch {
					failed++
				}
			}
			this.submitting = false
			if (done > 0) {
				showSuccess(n('folder_protection', '%n folder protected', '%n folders protected', done))
				this.$emit('changed')
			}
			if (failed > 0) {
				showError(n('folder_protection', 'Failed to protect %n folder', 'Failed to protect %n folders', failed))
			} else {
				this.$emit('close')
			}
		},

		openReasonDialog(groupFolder) {
			this.pendingGroupFolder = groupFolder
			this.pendingReason = ''
		},

		onReasonDialogOpen(open) {
			if (!open) {
				this.pendingGroupFolder = null
			}
		},

		/**
		 * Callback of the reason dialog's Protect button.
		 *
		 * @return {Promise<boolean>} false keeps the dialog open
		 */
		async protectPendingGroupFolder() {
			try {
				const { data } = await axios.post(generateUrl(PROTECT_URL), {
					path: this.pendingGroupFolder.path,
					reason: this.pendingReason || null,
				})
				if (!data.success) {
					throw new Error(data.message)
				}
				showSuccess(n('folder_protection', '%n folder protected', '%n folders protected', 1))
				this.$emit('changed')
				await this.loadGroupFolders()
				return true
			} catch (error) {
				showError(protectionErrorMessage(error, t('folder_protection', 'Failed to protect folder')))
				return false
			}
		},

		/**
		 * Callback of the remove dialog for a Team folder.
		 *
		 * @return {Promise<boolean>} whether the protection was removed
		 */
		async unprotectRemoving() {
			try {
				const { data } = await axios.post(generateUrl('/apps/folder_protection/api/unprotect'), { id: this.removing.protectionId })
				if (!data.success) {
					throw new Error(data.message)
				}
				showSuccess(t('folder_protection', 'Protection removed'))
				this.$emit('changed')
				await this.loadGroupFolders()
				return true
			} catch (error) {
				showError(protectionErrorMessage(error, t('folder_protection', 'Failed to remove protection')))
				if (error.response?.status === 404) {
					this.$emit('changed')
					await this.loadGroupFolders()
					return true
				}
				return false
			}
		},
	},
}
</script>

<style scoped>
.fp-add {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 4);
	min-height: 480px;
	padding: calc(var(--default-grid-baseline) * 6);
}

.fp-add__title {
	margin: 0;
	padding-inline-end: var(--default-clickable-area); /* room for the close button */
	font-size: calc(var(--default-font-size) * 1.4);
	font-weight: bold;
}

.fp-add__loading {
	margin: auto;
}

.fp-add__panel,
.fp-add__form {
	display: flex;
	flex: 1;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 4);
}

.fp-add__actions {
	display: flex;
	justify-content: flex-end;
	gap: calc(var(--default-grid-baseline) * 2);
	margin-top: auto;
}

/* Team folders */
.fp-gf-list {
	max-height: 50vh;
	overflow-y: auto;
}

.fp-gf {
	display: flex;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 3);
	padding: calc(var(--default-grid-baseline) * 3) var(--default-grid-baseline);
	border-bottom: 1px solid var(--color-border);
}

.fp-gf:last-child {
	border-bottom: none;
}

.fp-gf__info {
	display: flex;
	flex: 1;
	flex-direction: column;
	min-width: 0;
}

.fp-gf__name {
	font-weight: bold;
	overflow-wrap: anywhere;
}

.fp-gf__path,
.fp-gf__reason {
	color: var(--color-text-maxcontrast);
	font-size: var(--font-size-small, 13px);
}

.fp-gf__path {
	font-family: var(--font-face-monospace, monospace);
}

.fp-gf__partial {
	margin: var(--default-grid-baseline) 0 0;
	color: var(--color-warning-text);
	font-size: var(--font-size-small, 13px);
}

.fp-gf__actions {
	display: flex;
	flex-shrink: 0;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
}

.fp-gf__status {
	display: inline-flex;
	color: var(--color-text-maxcontrast);
	align-items: center;
	gap: var(--default-grid-baseline);
	font-size: var(--font-size-small, 13px);
	white-space: nowrap;
}

.fp-gf__status--partial {
	color: var(--color-warning-text);
}

/* Custom path */
.fp-add__field {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
}

.fp-add__label {
	font-weight: bold;
}

.fp-add__path-row {
	display: flex;
	align-items: flex-start;
	gap: calc(var(--default-grid-baseline) * 2);
}

/* The "/files/" prefix sits inside the input, at its start. */
.fp-add__path {
	--default-clickable-area: var(--fp-input-clickable-area, 48px);
	position: relative;
	flex: 1;
	min-width: 0;
}

.fp-add__path :deep(.fp-add__path-input) {
	padding-inline-start: calc(var(--input-padding-start) + var(--fp-prefix-width));
}

/* Positioned by fitPrefix(). Same font, size and line height as the typed text, so both
   share one baseline and read as a single path. */
.fp-add__prefix {
	position: absolute;
	display: flex;
	align-items: center;
	color: var(--color-text-maxcontrast);
	font-family: inherit;
	font-size: var(--default-font-size);
	line-height: normal;
	white-space: nowrap;
	pointer-events: none;
}

/* Browse button: same height as the field's visible box (its wrapper keeps 2px around it). */
.fp-add__path-row > .button-vue {
	margin-top: 2px;
}
</style>
