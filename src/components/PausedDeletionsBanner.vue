<template>
	<NcNoteCard
		v-if="activeTrips.length > 0"
		type="warning"
		class="fp-paused"
		:heading="heading">
		<ul class="fp-paused__list">
			<li v-for="trip in activeTrips" :key="trip.id" class="fp-paused__item">
				<div :id="`fp-paused-${trip.id}`" class="fp-paused__text">
					<p>{{ summary(trip) }}</p>
					<p class="fp-paused__detail">
						{{ detail(trip) }}
					</p>
				</div>
				<NcButton
					ref="releaseButtons"
					class="fp-paused__release"
					:disabled="releasing !== null"
					:aria-describedby="`fp-paused-${trip.id}`"
					@click="release(trip)">
					{{ t('folder_protection', 'Release') }}
				</NcButton>
			</li>
		</ul>
	</NcNoteCard>
</template>

<script>
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateOcsUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { formatDateTime, n, t } from '../l10n.js'

/**
 * Seconds since the epoch, the unit of the trip timestamps.
 *
 * @return {number}
 */
function nowSeconds() {
	return Math.floor(Date.now() / 1000)
}

export default {
	name: 'PausedDeletionsBanner',

	components: { NcButton, NcNoteCard },

	props: {
		/** Active trips from GET /api/guard. */
		trips: {
			type: Array,
			required: true,
		},
	},

	emits: ['released'],

	data() {
		return {
			now: nowSeconds(),
			releasing: null,
			timer: null,
		}
	},

	computed: {
		/** Trips whose pause has not run out since the page loaded. */
		activeTrips() {
			return this.trips.filter((trip) => trip.expiresAt > this.now)
		},

		heading() {
			const users = new Set(this.activeTrips.map((trip) => trip.userId)).size
			return n('folder_protection', 'Deletions paused for %n user', 'Deletions paused for %n users', users)
		},
	},

	mounted() {
		// Keeps "released automatically in ..." current and drops trips that expire while
		// the page is open.
		this.timer = window.setInterval(() => {
			this.now = nowSeconds()
		}, 60 * 1000)
	},

	beforeDestroy() {
		window.clearInterval(this.timer)
	},

	methods: {
		t,

		summary(trip) {
			const reached = t('folder_protection', '{user} reached the mass deletion limit in {folder}.', {
				user: trip.userName,
				folder: trip.visibleRoot || trip.path,
			})
			const minutes = Math.max(1, Math.ceil((trip.expiresAt - this.now) / 60))
			const ends = minutes < 60
				? n('folder_protection', 'Released automatically in %n minute.', 'Released automatically in %n minutes.', minutes)
				: n('folder_protection', 'Released automatically in %n hour.', 'Released automatically in %n hours.', Math.round(minutes / 60))
			return `${reached} ${ends}`
		},

		detail(trip) {
			const parts = [
				trip.deletedCount > 0
					? n('folder_protection', '%n item deleted', '%n items deleted', trip.deletedCount)
					: t('folder_protection', 'Deleting "{name}" was refused', { name: trip.refusedItem }),
				t('folder_protection', 'Paused until {date}', { date: formatDateTime(trip.expiresAt) }),
			]
			if (trip.restoredAt) {
				parts.push(t('folder_protection', 'Restored by the user'))
			}
			return parts.join(' · ')
		},

		async release(trip) {
			this.releasing = trip.id
			try {
				await axios.post(generateOcsUrl('/apps/folder_protection/api/v1/guard/{id}/release', { id: trip.id }), null, {
					headers: { 'OCS-APIRequest': 'true' },
				})
				showSuccess(t('folder_protection', 'Deletions released for {user}', { user: trip.userName }))
				this.$emit('released', trip)
			} catch {
				showError(t('folder_protection', 'Failed to release'))
			} finally {
				this.releasing = null
			}
		},

		/**
		 * Move focus to the first remaining "Release" button.
		 *
		 * @public
		 * @return {boolean} false when there is none left
		 */
		focusFirst() {
			const button = this.$refs.releaseButtons?.[0]
			if (!button) {
				return false
			}
			button.$el.focus()
			return true
		},
	},
}
</script>

<style scoped>
.fp-paused {
	max-width: 900px;
}

.fp-paused__list {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
	margin-top: calc(var(--default-grid-baseline) * 2);
}

.fp-paused__item {
	display: flex;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 4);
}

.fp-paused__text {
	flex: 1;
	min-width: 0;
}

.fp-paused__text p {
	margin: 0;
}

.fp-paused__detail {
	color: var(--color-text-maxcontrast);
}

.fp-paused__release {
	flex-shrink: 0;
}

@media (max-width: 600px) {
	.fp-paused__item {
		flex-direction: column;
		align-items: flex-start;
	}
}
</style>
