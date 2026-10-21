<template>
	<span class="fp-folder-icon" aria-hidden="true">
		<span class="fp-folder-icon__folder icon-folder" />
		<!-- eslint-disable-next-line vue/no-v-html -- static SVG constant from lock-icon.js -->
		<span class="fp-folder-icon__lock" v-html="lockIconSvg" />
	</span>
</template>

<script>
import { LOCK_SVG } from '../lock-icon.js'

/**
 * Folder icon with the lock badge, the same one the Files list shows: used for every
 * protected folder outside the Files app (admin list, dashboard widget).
 */
export default {
	name: 'ProtectedFolderIcon',

	data() {
		return {
			lockIconSvg: LOCK_SVG,
		}
	},
}
</script>

<style scoped>
.fp-folder-icon {
	position: relative;
	display: block;
	flex-shrink: 0;
	width: 44px;
	height: 44px;
}

.fp-folder-icon__folder {
	display: block;
	width: 44px;
	height: 44px;
	background-size: 44px 44px;
	background-repeat: no-repeat;
	background-position: center;
}

.fp-folder-icon__lock {
	position: absolute;
	right: 0;
	bottom: 4px;
	width: 14px;
	height: 14px;
	color: var(--color-text-maxcontrast);
	filter: drop-shadow(0 0 2px var(--color-main-background));
}

.fp-folder-icon__lock :deep(svg) {
	display: block;
	width: 100%;
	height: 100%;
}
</style>
