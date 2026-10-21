<template>
	<NcDialog
		class="fp-dialog"
		:name="t('folder_protection', 'Remove protection')"
		:buttons="buttons"
		size="small"
		@update:open="onUpdateOpen">
		<div class="fp-remove">
			<p>{{ t('folder_protection', 'Remove protection from "{name}"?', { name }) }}</p>
			<p class="fp-remove__detail">
				{{ t('folder_protection', 'The folder and its content are not deleted. Without protection, the folder can be moved, renamed or deleted like any other folder.') }}
			</p>
		</div>
	</NcDialog>
</template>

<script>
import NcDialog from '@nextcloud/vue/components/NcDialog'
import { t } from '../l10n.js'

/**
 * Confirmation before removing a protection. Mount it with v-if; it opens at once.
 */
export default {
	name: 'RemoveProtectionDialog',

	components: { NcDialog },

	props: {
		/** Folder name shown in the question */
		name: {
			type: String,
			required: true,
		},

		/** Removes the protection; resolves to true on success (false keeps the dialog open) */
		remove: {
			type: Function,
			required: true,
		},
	},

	emits: ['close'],

	data() {
		return {
			removed: false,
		}
	},

	computed: {
		buttons() {
			return [
				{
					label: t('folder_protection', 'Cancel'),
				},
				{
					label: t('folder_protection', 'Remove protection'),
					type: 'error',
					callback: async () => {
						this.removed = await this.remove()
						return this.removed
					},
				},
			]
		},
	},

	methods: {
		t,

		onUpdateOpen(open) {
			if (!open) {
				/** Fully closed; true when the protection was removed */
				this.$emit('close', this.removed)
			}
		},
	},
}
</script>

<style scoped>
.fp-remove {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
}

.fp-remove p {
	margin: 0;
}

.fp-remove__detail {
	color: var(--color-text-maxcontrast);
}
</style>
