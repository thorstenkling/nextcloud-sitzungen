<script setup lang="ts">
import { computed, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import {
	filterMeetings,
	loadMeetings,
	meetings,
	meetingsError,
	meetingsLoading,
	type MeetingFilter,
} from '../store'
import type { Meeting } from '../api'

const route = useRoute()

const filter = computed<MeetingFilter>(() => (route.meta.filter as MeetingFilter) ?? 'planned')

const titles: Record<MeetingFilter, string> = {
	planned: 'Geplante Sitzungen',
	active: 'Laufende Sitzungen',
	ended: 'Beendete Sitzungen',
	approved: 'Genehmigte Sitzungen',
}

const emptyTexts: Record<MeetingFilter, string> = {
	planned: 'Keine geplanten Sitzungen.',
	active: 'Keine laufenden Sitzungen.',
	ended: 'Keine beendeten Sitzungen mit offenem Protokoll.',
	approved: 'Keine genehmigten Sitzungen.',
}

const filteredMeetings = computed(() => filterMeetings(meetings.value, filter.value))

const statusLabels: Record<string, string> = {
	planned: 'Geplant',
	active: 'Laufend',
	ended: 'Beendet',
}

// An approved protocol wins over the workflow status in the display
function statusLabel(meeting: Meeting): string {
	if (meeting.protocolStatus === 'approved') {
		return 'Genehmigt'
	}
	return statusLabels[meeting.status] ?? meeting.status
}

// Meeting times are stored as naive wall time (the API tags them +00:00).
// Display them as entered, formatted in the user's Nextcloud locale,
// instead of converting them to the browser timezone.
const dateTimeFormat: Intl.DateTimeFormatOptions = {
	dateStyle: 'medium',
	timeStyle: 'short',
	timeZone: 'UTC',
}

onMounted(loadMeetings)
</script>

<template>
	<div class="meetings-view">
		<h2>{{ titles[filter] }}</h2>

		<NcNoteCard v-if="meetingsError" type="error">
			{{ meetingsError }}
		</NcNoteCard>

		<div v-if="meetingsLoading" class="detail-loading">
			<NcLoadingIcon :size="32" />
			Sitzungen werden geladen …
		</div>

		<template v-else>
			<table v-if="filteredMeetings.length" class="meetings-table">
				<thead>
					<tr>
						<th>Titel</th>
						<th>Beginn</th>
						<th>Status</th>
						<th>Tagesordnung finalisiert</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="meeting in filteredMeetings" :key="meeting.id">
						<td>
							<RouterLink :to="{ name: 'meeting', params: { id: meeting.id } }">
								{{ meeting.title }}
							</RouterLink>
						</td>
						<td>
							<NcDateTime
								:timestamp="new Date(meeting.startDate)"
								:relative-time="false"
								:format="dateTimeFormat" />
						</td>
						<td>{{ statusLabel(meeting) }}</td>
						<td>{{ meeting.agendaFinalized ? 'Ja' : 'Nein' }}</td>
					</tr>
				</tbody>
			</table>
			<p v-else>
				{{ emptyTexts[filter] }}
			</p>
		</template>
	</div>
</template>

<style scoped>
.meetings-view {
	padding: 16px;
	max-width: 800px;
}

.detail-loading {
	display: flex;
	align-items: center;
	gap: 8px;
	margin: 16px 0;
}

.meetings-table {
	width: 100%;
	border-collapse: collapse;
	margin: 16px 0;
}

.meetings-table th,
.meetings-table td {
	text-align: left;
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
}
</style>
