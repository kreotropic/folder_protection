<template>
	<div class="fp-picker">
		<NcLoadingIcon v-if="loadingRoot" class="fp-picker__loading" :name="t('folder_protection', 'Loading…')" />
		<NcNoteCard v-else-if="error" type="error" :text="error" />
		<NcEmptyContent v-else-if="flatTree.length === 0" :name="t('folder_protection', 'No folders found.')">
			<template #icon>
				<NcIconSvgWrapper :path="mdiFolder" />
			</template>
		</NcEmptyContent>

		<ul v-else class="fp-picker__tree" :aria-label="t('folder_protection', 'Folders')">
			<li
				v-for="node in flatTree"
				:key="node.path"
				class="fp-picker__node"
				:style="{ paddingInlineStart: `${node.depth * 24}px` }">
				<NcButton
					v-if="node.hasChildren"
					variant="tertiary"
					:aria-label="expandLabel(node)"
					:aria-expanded="node.expanded ? 'true' : 'false'"
					@click="toggle(node)">
					<template #icon>
						<NcLoadingIcon v-if="node.loadingChildren" :size="20" />
						<NcIconSvgWrapper v-else :path="node.expanded ? mdiChevronDown : mdiChevronRight" directional />
					</template>
				</NcButton>
				<span v-else class="fp-picker__spacer" />

				<NcCheckboxRadioSwitch
					class="fp-picker__check"
					:model-value="node.isProtected || isSelected(node.path)"
					:disabled="node.isProtected"
					@update:model-value="toggleSelect(node.path)">
					<NcIconSvgWrapper class="fp-picker__folder" :path="mdiFolder" inline />
					{{ node.name }}
					<span v-if="node.isProtected" class="fp-picker__protected">
						<NcIconSvgWrapper :svg="lockIconSvg" :size="16" />
						{{ t('folder_protection', 'Already protected') }}
					</span>
				</NcCheckboxRadioSwitch>
			</li>
		</ul>

		<div class="fp-picker__footer">
			<NcTextArea
				v-model="reason"
				:label="t('folder_protection', 'Reason (optional)')"
				:placeholder="t('folder_protection', 'Why is this folder protected?')"
				resize="vertical"
				rows="3" />
			<div class="fp-picker__actions">
				<NcButton @click="$emit('cancel')">
					{{ t('folder_protection', 'Cancel') }}
				</NcButton>
				<NcButton
					variant="primary"
					:disabled="selectedPaths.length === 0 || submitting"
					@click="confirm">
					{{ submitting
						? t('folder_protection', 'Adding…')
						: n('folder_protection', 'Protect %n folder', 'Protect %n folders', selectedPaths.length) }}
				</NcButton>
			</div>
		</div>
	</div>
</template>

<script>
import { mdiChevronDown, mdiChevronRight, mdiFolder } from '@mdi/js'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import { n, t } from '../l10n.js'
import { LOCK_SVG } from '../lock-icon.js'

/**
 * Folder tree of the current user's files (lazy, one level per expand), to protect
 * several folders at once.
 */
export default {
	name: 'FolderPicker',

	components: { NcButton, NcCheckboxRadioSwitch, NcEmptyContent, NcIconSvgWrapper, NcLoadingIcon, NcNoteCard, NcTextArea },

	props: {
		/** The parent is saving the protections */
		submitting: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['done', 'cancel'],

	setup() {
		return { mdiChevronDown, mdiChevronRight, mdiFolder }
	},

	data() {
		return {
			flatTree: [],
			loadingRoot: true,
			selectedPaths: [],
			reason: '',
			error: null,
			lockIconSvg: LOCK_SVG,
		}
	},

	mounted() {
		this.loadRoot()
	},

	methods: {
		t,
		n,

		expandLabel(node) {
			return node.expanded
				? t('folder_protection', 'Collapse "{name}"', { name: node.name })
				: t('folder_protection', 'Expand "{name}"', { name: node.name })
		},

		isSelected(path) {
			return this.selectedPaths.includes(path)
		},

		toggleSelect(path) {
			const i = this.selectedPaths.indexOf(path)
			if (i === -1) {
				this.selectedPaths.push(path)
			} else {
				this.selectedPaths.splice(i, 1)
			}
		},

		async loadRoot() {
			this.loadingRoot = true
			this.error = null
			try {
				const items = await this.fetchItems('/files')
				this.flatTree = items.map((item) => this.makeNode(item, 0))
			} catch {
				this.error = t('folder_protection', 'Could not load folders.')
			} finally {
				this.loadingRoot = false
			}
		},

		async toggle(node) {
			if (node.expanded) {
				this.collapse(node)
			} else {
				await this.expand(node)
			}
		},

		collapse(node) {
			const prefix = node.path + '/'
			const idx = this.flatTree.indexOf(node)
			let end = idx + 1
			while (end < this.flatTree.length && this.flatTree[end].path.startsWith(prefix)) {
				end++
			}
			this.flatTree.splice(idx + 1, end - idx - 1)
			node.expanded = false
		},

		async expand(node) {
			if (node.loadingChildren) {
				return
			}
			node.loadingChildren = true
			try {
				const items = await this.fetchItems(node.path)
				const children = items.map((item) => this.makeNode(item, node.depth + 1))
				const idx = this.flatTree.indexOf(node)
				this.flatTree.splice(idx + 1, 0, ...children)
				node.expanded = true
			} catch {
				// silently ignore — arrow stays collapsed
			} finally {
				node.loadingChildren = false
			}
		},

		makeNode(item, depth) {
			return {
				name: item.name,
				path: item.path,
				isProtected: item.isProtected,
				hasChildren: item.hasChildren,
				depth,
				expanded: false,
				loadingChildren: false,
			}
		},

		async fetchItems(dbPath) {
			const url = generateUrl('/apps/folder_protection/api/browse')
			const resp = await axios.get(url, { params: { path: dbPath } })
			return resp.data.items
		},

		confirm() {
			if (this.selectedPaths.length === 0) {
				return
			}
			this.$emit('done', { paths: this.selectedPaths.slice(), reason: this.reason })
		},
	},
}
</script>

<style scoped>
.fp-picker {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
	min-height: 0;
}

.fp-picker__loading {
	margin: calc(var(--default-grid-baseline) * 10) 0;
}

.fp-picker__tree {
	max-height: 50vh;
	padding: var(--default-grid-baseline);
	overflow-y: auto;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large);
}

.fp-picker__node {
	display: flex;
	align-items: center;
	gap: var(--default-grid-baseline);
}

/* Keeps leaf checkboxes aligned with the ones that have an expand button. */
.fp-picker__spacer {
	flex-shrink: 0;
	width: var(--default-clickable-area);
}

.fp-picker__check {
	flex: 1;
	min-width: 0;
}

.fp-picker__folder {
	color: var(--color-primary-element);
}

.fp-picker__protected {
	display: inline-flex;
	align-items: center;
	gap: var(--default-grid-baseline);
	margin-inline-start: calc(var(--default-grid-baseline) * 2);
	color: var(--color-text-maxcontrast);
}

.fp-picker__footer {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
}

.fp-picker__actions {
	display: flex;
	justify-content: flex-end;
	gap: calc(var(--default-grid-baseline) * 2);
}
</style>
