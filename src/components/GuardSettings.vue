<template>
	<section class="fp-section" aria-labelledby="fp-guard-heading">
		<h3 id="fp-guard-heading" class="fp-section__title">
			{{ t('folder_protection', 'Mass deletion guard') }}
		</h3>
		<p class="fp-section__hint">
			{{ t('folder_protection', 'Content inside a protected folder can be deleted. The guard stops a user who deletes too much of it in a short time, for example when a protected folder is deleted in Windows Explorer and the desktop client removes its content file by file. Further deletions there are refused, the desktop client restores what was removed locally, and the user can restore the deleted items from a notification.') }}
		</p>

		<NcLoadingIcon v-if="!saved" :name="t('folder_protection', 'Loading…')" />

		<form v-else class="fp-guard" @submit.prevent="save">
			<NcNoteCard
				v-if="!settings.countingAvailable"
				type="warning"
				:text="t('folder_protection', 'No memory cache (Redis or APCu) is configured, so deletions cannot be counted and the guard has no effect.')" />

			<NcCheckboxRadioSwitch v-model="form.enabled">
				{{ t('folder_protection', 'Stop mass deletions in protected folders') }}
			</NcCheckboxRadioSwitch>

			<div class="fp-guard__grid">
				<div
					v-for="field in fields"
					:key="field.key"
					class="fp-guard__field"
					:class="{ 'fp-guard__field--disabled': !form.enabled }">
					<label :for="field.id" class="fp-guard__label">{{ field.label }}</label>
					<div class="fp-guard__control">
						<NcInputField
							:id="field.id"
							v-model="form[field.key]"
							type="number"
							label-outside
							:min="field.min"
							:max="field.max"
							step="1"
							inputmode="numeric"
							input-class="fp-guard__number"
							:disabled="!form.enabled"
							:helper-text="field.help"
							:aria-describedby="`${field.id}-unit`" />
						<span :id="`${field.id}-unit`" class="fp-guard__unit">{{ field.unit }}</span>
					</div>
				</div>
			</div>

			<p
				class="fp-guard__summary"
				:class="{ 'fp-guard__summary--error': blockingMessage !== null }"
				aria-live="polite"
				aria-atomic="true">
				{{ blockingMessage || summary }}
			</p>

			<p class="fp-section__hint">
				{{ t('folder_protection', 'Limits apply per user and per protected folder. Deleting a subfolder counts everything inside it. A deletion that would go over a limit is refused before anything is deleted; only a single file may cross the size limit, so that large files can still be deleted.') }}
			</p>

			<NcButton type="submit" variant="primary" :disabled="!canSave">
				{{ saving ? t('folder_protection', 'Saving…') : t('folder_protection', 'Save') }}
			</NcButton>
		</form>
	</section>
</template>

<script>
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { getCanonicalLocale } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcInputField from '@nextcloud/vue/components/NcInputField'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { n, t } from '../l10n.js'

// Same bounds as DeleteGuardService::saveSettings(), so the form never sends
// something the server refuses.
const MAX_ITEMS = 1000000
const MAX_MB = 100000000
const MAX_WINDOW_MINUTES = 1440
const MAX_BLOCK_HOURS = 720

const FIELDS = ['enabled', 'maxItems', 'maxMb', 'windowMinutes', 'blockHours']

/**
 * The editable part of the guard settings, as sent to the server.
 *
 * @param {object} settings settings as returned by GET /api/guard
 * @return {object}
 */
function pickForm(settings) {
	return Object.fromEntries(FIELDS.map((key) => [key, settings[key]]))
}

export default {
	name: 'GuardSettings',

	components: { NcButton, NcCheckboxRadioSwitch, NcInputField, NcLoadingIcon, NcNoteCard },

	props: {
		/** Settings from GET /api/guard, null while loading. */
		settings: {
			type: Object,
			default: null,
		},
	},

	emits: ['saved'],

	data() {
		return {
			form: null,
			// Last loaded or saved state: Save is enabled only when the form differs.
			saved: null,
			saving: false,
		}
	},

	computed: {
		fields() {
			const { maxItems, windowMinutes, blockHours } = this.form
			return [
				{
					key: 'maxItems',
					id: 'fp-guard-items',
					label: t('folder_protection', 'Maximum items deleted'),
					unit: n('folder_protection', 'item', 'items', maxItems),
					help: t('folder_protection', '0 = no limit'),
					min: 0,
					max: MAX_ITEMS,
				},
				{
					key: 'maxMb',
					id: 'fp-guard-mb',
					label: t('folder_protection', 'Maximum size deleted'),
					unit: t('folder_protection', 'MB'),
					help: t('folder_protection', '0 = no limit'),
					min: 0,
					max: MAX_MB,
				},
				{
					key: 'windowMinutes',
					id: 'fp-guard-window',
					label: t('folder_protection', 'Within'),
					unit: n('folder_protection', 'minute', 'minutes', windowMinutes),
					help: '',
					min: 1,
					max: MAX_WINDOW_MINUTES,
				},
				{
					key: 'blockHours',
					id: 'fp-guard-hours',
					label: t('folder_protection', 'Pause deletions for'),
					unit: n('folder_protection', 'hour', 'hours', blockHours),
					help: '',
					min: 1,
					max: MAX_BLOCK_HOURS,
				},
			]
		},

		dirty() {
			return FIELDS.some((key) => this.form[key] !== this.saved[key])
		},

		/** A value the server would refuse, or null. */
		validationError() {
			const { maxItems, maxMb, windowMinutes, blockHours } = this.form
			const format = (value) => value.toLocaleString(getCanonicalLocale())
			if (![maxItems, maxMb, windowMinutes, blockHours].every(Number.isInteger)) {
				return t('folder_protection', 'Enter a whole number in every field.')
			}
			if (maxItems < 0 || maxItems > MAX_ITEMS) {
				return t('folder_protection', 'Maximum items must be between 0 and {max}.', { max: format(MAX_ITEMS) })
			}
			if (maxMb < 0 || maxMb > MAX_MB) {
				return t('folder_protection', 'Maximum size must be between 0 and {max} MB.', { max: format(MAX_MB) })
			}
			if (windowMinutes < 1 || windowMinutes > MAX_WINDOW_MINUTES) {
				return t('folder_protection', 'The time window must be between 1 and {max} minutes.', { max: format(MAX_WINDOW_MINUTES) })
			}
			if (blockHours < 1 || blockHours > MAX_BLOCK_HOURS) {
				return t('folder_protection', 'The pause must be between 1 and {max} hours.', { max: format(MAX_BLOCK_HOURS) })
			}
			return null
		},

		/** Message that also keeps Save disabled, or null. */
		blockingMessage() {
			if (this.validationError) {
				return this.validationError
			}
			if (this.form.enabled && this.form.maxItems === 0 && this.form.maxMb === 0) {
				return t('folder_protection', 'Both limits are 0, so the guard never triggers. Set at least one limit to save.')
			}
			return null
		},

		summary() {
			const { enabled, maxItems, maxMb, windowMinutes, blockHours } = this.form
			if (!enabled) {
				return t('folder_protection', 'The guard is off: deletions in protected folders are never paused.')
			}
			const items = n('folder_protection', '%n item', '%n items', maxItems)
			const size = t('folder_protection', '{size} MB', { size: maxMb })
			let limit = items
			if (maxItems > 0 && maxMb > 0) {
				limit = t('folder_protection', '{items} or {size}', { items, size })
			} else if (maxMb > 0) {
				limit = size
			}
			return t('folder_protection', 'Once a user has deleted {limit} from the same protected folder within {window}, further deletions are refused for {pause}.', {
				limit,
				window: n('folder_protection', '%n minute', '%n minutes', windowMinutes),
				pause: n('folder_protection', '%n hour', '%n hours', blockHours),
			})
		},

		canSave() {
			return this.dirty && !this.saving && this.blockingMessage === null
		},
	},

	watch: {
		settings: {
			immediate: true,
			handler(settings) {
				// Only the first load fills the form: the parent reloads the guard after a
				// release, and that must not wipe unsaved edits.
				if (settings && !this.saved) {
					this.reset(settings)
				}
			},
		},
	},

	methods: {
		t,

		reset(settings) {
			this.form = pickForm(settings)
			this.saved = pickForm(settings)
		},

		async save() {
			if (!this.canSave) {
				return
			}
			this.saving = true
			try {
				const { data } = await axios.post(generateUrl('/apps/folder_protection/api/guard/settings'), this.form)
				this.reset(data.settings)
				this.$emit('saved', data.settings)
				showSuccess(t('folder_protection', 'Settings saved'))
			} catch (e) {
				showError(e.response?.status === 400
					? t('folder_protection', 'Invalid limits: set at least one limit, a window of 1 to 1440 minutes and a pause of 1 to 720 hours.')
					: t('folder_protection', 'Failed to save the settings'))
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.fp-guard {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: calc(var(--default-grid-baseline) * 3);
}

.fp-guard > * {
	margin: 0;
}

.fp-guard__grid {
	display: grid;
	grid-template-columns: repeat(2, minmax(0, 260px));
	gap: calc(var(--default-grid-baseline) * 4) calc(var(--default-grid-baseline) * 6);
	align-items: start;
}

.fp-guard__field {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
}

.fp-guard__label {
	font-weight: bold;
}

.fp-guard__field--disabled .fp-guard__label {
	color: var(--color-text-maxcontrast);
}

.fp-guard__control {
	--default-clickable-area: var(--fp-input-clickable-area, 48px);
	position: relative;
}

/* The unit sits inside the input, at its end; the input keeps room for it. */
.fp-guard__control :deep(.fp-guard__number) {
	padding-inline-end: 80px;
}

.fp-guard__unit {
	position: absolute;
	inset-block-start: 0;
	inset-inline-end: calc(var(--default-grid-baseline) * 3);
	display: flex;
	align-items: center;
	height: var(--default-clickable-area);
	color: var(--color-text-maxcontrast);
	pointer-events: none;
}

.fp-guard__field--disabled .fp-guard__unit {
	opacity: 0.4;
}

.fp-guard__summary {
	max-width: 540px;
	padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 3);
	border-inline-start: 4px solid var(--color-primary-element);
	border-radius: var(--border-radius);
	background: var(--color-background-hover);
}

.fp-guard__summary--error {
	border-inline-start-color: var(--color-error);
	color: var(--color-error-text);
}

@media (max-width: 600px) {
	.fp-guard__grid {
		grid-template-columns: minmax(0, 1fr);
		width: 100%;
	}
}
</style>
