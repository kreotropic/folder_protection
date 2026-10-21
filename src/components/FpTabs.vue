<template>
	<div class="fp-tabs" role="tablist" :aria-label="ariaLabel">
		<button
			v-for="(tab, index) in tabs"
			:id="tabId(tab.id)"
			:key="tab.id"
			ref="tabButtons"
			type="button"
			role="tab"
			class="fp-tabs__tab"
			:class="{ 'fp-tabs__tab--active': selected === tab.id }"
			:aria-selected="selected === tab.id ? 'true' : 'false'"
			:aria-controls="panelId(tab.id)"
			:tabindex="selected === tab.id ? 0 : -1"
			@click="$emit('select', tab.id)"
			@keydown="onKeydown($event, index)">
			{{ tab.label }}
			<NcCounterBubble v-if="tab.count !== undefined && tab.count !== null" :count="tab.count" />
		</button>
	</div>
</template>

<script>
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'

/**
 * Tab bar following the WAI-ARIA tabs pattern (automatic activation). The panels
 * belong to the parent: give each one id `${idPrefix}-panel-${tab.id}`, role
 * "tabpanel" and aria-labelledby `${idPrefix}-tab-${tab.id}`.
 */
export default {
	name: 'FpTabs',

	components: { NcCounterBubble },

	props: {
		/** [{ id, label, count? }] in display order */
		tabs: {
			type: Array,
			required: true,
		},

		/** id of the active tab */
		selected: {
			type: String,
			required: true,
		},

		/** Accessible name of the tab list */
		ariaLabel: {
			type: String,
			required: true,
		},

		/** Prefix of the tab and panel ids, unique on the page */
		idPrefix: {
			type: String,
			required: true,
		},
	},

	emits: ['select'],

	methods: {
		tabId(id) {
			return `${this.idPrefix}-tab-${id}`
		},

		panelId(id) {
			return `${this.idPrefix}-panel-${id}`
		},

		onKeydown(event, index) {
			const last = this.tabs.length - 1
			const target = {
				ArrowRight: index === last ? 0 : index + 1,
				ArrowLeft: index === 0 ? last : index - 1,
				Home: 0,
				End: last,
			}[event.key]
			if (target === undefined) {
				return
			}
			event.preventDefault()
			this.$emit('select', this.tabs[target].id)
			this.$refs.tabButtons[target].focus()
		},

		/**
		 * Move focus to a tab.
		 *
		 * @public
		 * @param {string} id the tab to focus
		 */
		focus(id) {
			this.$refs.tabButtons[this.tabs.findIndex((tab) => tab.id === id)]?.focus()
		},
	},
}
</script>

<style scoped>
.fp-tabs {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 2);
	border-bottom: 1px solid var(--color-border-dark);
}

.fp-tabs__tab {
	display: inline-flex;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
	min-height: 44px;
	margin: 0 0 -1px;
	padding: 0 calc(var(--default-grid-baseline) * 3);
	border: none;
	border-bottom: 3px solid transparent;
	border-radius: var(--border-radius-element, var(--border-radius)) var(--border-radius-element, var(--border-radius)) 0 0;
	background: transparent;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
	cursor: pointer;
}

.fp-tabs__tab:hover {
	background: var(--color-background-hover);
	color: var(--color-main-text);
}

.fp-tabs__tab:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: -2px;
}

.fp-tabs__tab--active {
	border-bottom-color: var(--color-primary-element);
	color: var(--color-main-text);
	font-weight: bold;
}
</style>
