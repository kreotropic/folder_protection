<template>
	<section class="fp-section" aria-labelledby="fp-display-heading">
		<h3 id="fp-display-heading" class="fp-section__title">
			{{ t('folder_protection', 'Display') }}
		</h3>
		<NcCheckboxRadioSwitch
			:model-value="showLocks"
			:loading="saving"
			:disabled="saving"
			@update:model-value="onToggle">
			<!-- eslint-disable-next-line vue/no-v-html -- static SVG constant from lock-icon.js -->
			<span class="fp-display__icon" aria-hidden="true" v-html="lockIconSvg" />
			{{ t('folder_protection', 'Show lock icons on protected folders in the file list') }}
			<span class="fp-display__scope">{{ t('folder_protection', '(applies to all users)') }}</span>
		</NcCheckboxRadioSwitch>
	</section>
</template>

<script>
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { generateUrl } from '@nextcloud/router'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import { t } from '../l10n.js'
import { LOCK_SVG } from '../lock-icon.js'

export default {
	name: 'DisplaySettings',

	components: { NcCheckboxRadioSwitch },

	data() {
		return {
			// Provided on every page by Application::boot(), saved on change (no Save button).
			showLocks: loadState('folder_protection', 'show_lock_icons', true),
			saving: false,
			lockIconSvg: LOCK_SVG,
		}
	},

	methods: {
		t,

		async onToggle(value) {
			const previous = this.showLocks
			this.showLocks = value
			this.saving = true
			try {
				await axios.post(generateUrl('/apps/folder_protection/api/settings/display'), { showLockIcons: value })
				window.FolderProtectionUI?.setLocksVisible(value)
				showSuccess(t('folder_protection', 'Settings saved'))
			} catch {
				this.showLocks = previous
				showError(t('folder_protection', 'Failed to save the settings'))
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.fp-display__icon {
	display: inline-flex;
	width: 14px;
	height: 14px;
	margin-inline-end: 2px;
	vertical-align: text-bottom;
	color: var(--color-text-maxcontrast);
}

.fp-display__icon :deep(svg) {
	width: 100%;
	height: 100%;
}

.fp-display__scope {
	color: var(--color-text-maxcontrast);
}
</style>
