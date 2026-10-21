<template>
	<div class="fp-widget">
		<NcDashboardWidget
			:items="items"
			:loading="loading"
			:empty-content-message="emptyMessage">
			<template #default="{ item }">
				<NcDashboardWidgetItem v-bind="item">
					<template #avatar>
						<ProtectedFolderIcon />
					</template>
				</NcDashboardWidgetItem>
			</template>
			<template #emptyContentIcon>
				<NcIconSvgWrapper :path="mdiFolderLockOutline" />
			</template>
		</NcDashboardWidget>

		<a :href="adminUrl" class="fp-widget__manage">
			{{ t('folder_protection', 'Manage protections') }}
		</a>
	</div>
</template>

<script>
import { mdiFolderLockOutline } from '@mdi/js'
import axios from '@nextcloud/axios'
import { formatFileSize } from '@nextcloud/files'
import { generateUrl } from '@nextcloud/router'
import NcDashboardWidget from '@nextcloud/vue/components/NcDashboardWidget'
import NcDashboardWidgetItem from '@nextcloud/vue/components/NcDashboardWidgetItem'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import ProtectedFolderIcon from './ProtectedFolderIcon.vue'
import { t } from '../l10n.js'

/**
 * Path as the user sees it in Files: a Team folder is stored as
 * /__groupfolders/{id}[/sub] and shown under its mount point name, which the API
 * already resolves into display_name.
 *
 * @param {object} folder a folder from GET /api/widget/data
 * @return {string} path relative to the user's files, without leading slash
 */
function visiblePath(folder) {
	if (folder.is_group_folder && folder.display_name && folder.display_name !== folder.path) {
		return folder.display_name + folder.path.replace(/^\/__groupfolders\/\d+/, '')
	}
	return folder.path.replace(/^\/files\//, '')
}

/**
 * Protected folders as a standard dashboard widget: each item opens the folder in
 * Files, and the link below the list opens the admin page.
 */
export default {
	name: 'ProtectedFoldersWidget',

	components: { NcDashboardWidget, NcDashboardWidgetItem, NcIconSvgWrapper, ProtectedFolderIcon },

	setup() {
		return { mdiFolderLockOutline }
	},

	data() {
		return {
			folders: [],
			loading: true,
			failed: false,
		}
	},

	computed: {
		adminUrl() {
			return generateUrl('/settings/admin/folder_protection')
		},

		items() {
			return this.folders.map((folder) => {
				const path = visiblePath(folder)
				return {
					id: String(folder.id),
					mainText: path,
					subText: [folder.size >= 0 ? formatFileSize(folder.size, true) : null, folder.reason]
						.filter(Boolean)
						.join(' · '),
					targetUrl: generateUrl('/apps/files/') + '?dir=' + encodeURIComponent('/' + path),
				}
			})
		},

		emptyMessage() {
			return this.failed
				? t('folder_protection', 'Failed to load protected folders')
				: t('folder_protection', 'No protected folders')
		},
	},

	async mounted() {
		try {
			const response = await axios.get(generateUrl('/apps/folder_protection/api/widget/data'))
			this.folders = response.data.folders || []
		} catch {
			this.failed = true
		} finally {
			this.loading = false
		}
	},

	methods: {
		t,
	},
}
</script>

<style scoped>
.fp-widget {
	display: flex;
	flex-direction: column;
	height: 100%;
}

/* Same look as NcDashboardWidget's own "more" link. */
.fp-widget__manage {
	display: block;
	margin-top: auto;
	color: var(--color-text-maxcontrast);
	line-height: 60px;
	text-align: center;
	cursor: pointer;
}

.fp-widget__manage:hover,
.fp-widget__manage:focus-visible {
	border-radius: var(--border-radius-large);
	background-color: var(--color-background-hover);
	color: var(--color-main-text);
}
</style>
