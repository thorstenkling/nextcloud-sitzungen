<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import {
	addAgendaItem,
	endMeeting,
	errorMessage,
	fetchMeeting,
	finalizeAgenda,
	setMinuteTaker,
	startMeeting,
} from '../api'
import type { MeetingDetails } from '../api'
import { loadMeetings } from '../store'

const route = useRoute()

const details = ref<MeetingDetails | null>(null)
const loading = ref(true)
const error = ref<string | null>(null)
const actionError = ref<string | null>(null)
const busy = ref<string | null>(null)

const newItemTitle = ref('')
const minuteTakerInput = ref('')

const statusLabels: Record<string, string> = {
	planned: 'Geplant',
	active: 'Laufend',
	ended: 'Beendet',
}

const protocolStatusLabels: Record<string, string> = {
	draft: 'Entwurf',
	pending_approval: 'Zur Genehmigung',
	approved: 'Genehmigt',
}

function meetingId(): number {
	return Number(route.params.id)
}

// Meeting times are stored as naive wall time (the API tags them +00:00).
// Display them as entered, formatted in the user's Nextcloud locale,
// instead of converting them to the browser timezone.
const dateTimeFormat: Intl.DateTimeFormatOptions = {
	dateStyle: 'medium',
	timeStyle: 'short',
	timeZone: 'UTC',
}

async function load() {
	loading.value = true
	error.value = null
	try {
		details.value = await fetchMeeting(meetingId())
		minuteTakerInput.value = details.value.meeting.minuteTaker ?? ''
	} catch (e) {
		error.value = errorMessage(e)
		details.value = null
	} finally {
		loading.value = false
	}
}

async function runAction(key: string, fn: () => Promise<unknown>) {
	actionError.value = null
	busy.value = key
	try {
		await fn()
		// reload the detail and the shared list so the sidebar groups stay in sync
		await Promise.all([load(), loadMeetings()])
	} catch (e) {
		actionError.value = errorMessage(e)
	} finally {
		busy.value = null
	}
}

async function submitAgendaItem() {
	if (!newItemTitle.value.trim()) {
		return
	}
	const title = newItemTitle.value.trim()
	await runAction('addItem', async () => {
		await addAgendaItem(meetingId(), title)
		newItemTitle.value = ''
	})
}

onMounted(load)
watch(() => route.params.id, load)
</script>

<template>
	<div class="meeting-detail">
		<p>
			<RouterLink :to="{ name: 'planned' }">
				← Sitzungsübersicht
			</RouterLink>
		</p>

		<NcNoteCard v-if="error" type="error">
			{{ error }}
		</NcNoteCard>

		<div v-if="loading" class="loading">
			<NcLoadingIcon :size="32" />
			Sitzung wird geladen …
		</div>

		<template v-if="details">
			<h2>{{ details.meeting.title }}</h2>

			<dl class="fields">
				<dt>Beginn</dt>
				<dd>
					<NcDateTime
						:timestamp="new Date(details.meeting.startDate)"
						:relative-time="false"
						:format="dateTimeFormat" />
				</dd>
				<dt>Ende</dt>
				<dd>
					<NcDateTime
						v-if="details.meeting.endDate"
						:timestamp="new Date(details.meeting.endDate)"
						:relative-time="false"
						:format="dateTimeFormat" />
					<template v-else>
						–
					</template>
				</dd>
				<dt>Status</dt>
				<dd>{{ statusLabels[details.meeting.status] ?? details.meeting.status }}</dd>
				<dt>Tagesordnung finalisiert</dt>
				<dd>{{ details.meeting.agendaFinalized ? 'Ja' : 'Nein' }}</dd>
				<dt>Tagesordnung genehmigt</dt>
				<dd>{{ details.meeting.agendaApproved ? 'Ja' : 'Nein' }}</dd>
				<dt>Protokollstatus</dt>
				<dd>{{ protocolStatusLabels[details.meeting.protocolStatus] ?? details.meeting.protocolStatus }}</dd>
				<dt>Schriftführer</dt>
				<dd>{{ details.meeting.minuteTaker ?? '–' }}</dd>
				<dt>Erstellt von</dt>
				<dd>{{ details.meeting.createdBy }}</dd>
			</dl>

			<NcNoteCard v-if="actionError" type="error">
				{{ actionError }}
			</NcNoteCard>

			<section class="actions">
				<h3>Aktionen</h3>
				<div class="action-row">
					<NcButton
						variant="primary"
						:disabled="busy !== null || details.meeting.agendaFinalized"
						@click="runAction('finalize', () => finalizeAgenda(meetingId()))">
						Tagesordnung finalisieren
					</NcButton>
					<NcButton
						variant="primary"
						:disabled="busy !== null || details.meeting.status !== 'planned'"
						@click="runAction('start', () => startMeeting(meetingId()))">
						Sitzung starten
					</NcButton>
					<NcButton
						variant="primary"
						:disabled="busy !== null || details.meeting.status !== 'active'"
						@click="runAction('end', () => endMeeting(meetingId()))">
						Sitzung beenden
					</NcButton>
				</div>
				<form class="action-row" @submit.prevent="runAction('minuteTaker', () => setMinuteTaker(meetingId(), minuteTakerInput.trim()))">
					<NcTextField v-model="minuteTakerInput" label="Schriftführer (Benutzer-ID)" :disabled="busy !== null" />
					<NcButton variant="secondary" type="submit" :disabled="busy !== null || !minuteTakerInput.trim()">
						Schriftführer setzen
					</NcButton>
				</form>
				<form class="action-row" @submit.prevent="submitAgendaItem">
					<NcTextField v-model="newItemTitle" label="Neuer Tagesordnungspunkt" :disabled="busy !== null" />
					<NcButton variant="secondary" type="submit" :disabled="busy !== null || !newItemTitle.trim()">
						Tagesordnungspunkt hinzufügen
					</NcButton>
				</form>
			</section>

			<section>
				<h3>Teilnehmer</h3>
				<ul v-if="details.participants.length">
					<li v-for="participant in details.participants" :key="participant.id">
						{{ participant.userId }} (<NcDateTime
							:timestamp="new Date(participant.participantTimestamp)"
							:relative-time="false"
							:format="dateTimeFormat" />)
					</li>
				</ul>
				<p v-else>
					Keine Teilnehmer erfasst.
				</p>
			</section>

			<section>
				<h3>Tagesordnung</h3>
				<div v-for="item in details.items" :key="item.id" class="agenda-item">
					<h4>
						{{ item.position }}. {{ item.title }}
						<span class="meta">— angelegt von {{ item.createdBy }}</span>
					</h4>
					<div v-for="entry in item.protocolEntries" :key="entry.id" class="protocol-entry">
						<p>{{ entry.content }}</p>
						<p class="meta">
							{{ entry.author }} — <NcDateTime
								:timestamp="new Date(entry.createdAt)"
								:relative-time="false"
								:format="dateTimeFormat" />
						</p>
					</div>
					<p v-if="!item.protocolEntries || !item.protocolEntries.length" class="meta">
						Keine Protokolleinträge.
					</p>
				</div>
				<p v-if="!details.items.length">
					Keine Tagesordnungspunkte.
				</p>
			</section>
		</template>
	</div>
</template>

<style scoped>
.meeting-detail {
	padding: 16px;
	max-width: 800px;
}

.loading {
	display: flex;
	align-items: center;
	gap: 8px;
	margin: 16px 0;
}

.fields {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 4px 16px;
	margin: 16px 0;
}

.fields dt {
	font-weight: bold;
}

.fields dd {
	margin: 0;
}

.actions {
	margin: 24px 0;
}

.action-row {
	display: flex;
	align-items: flex-end;
	gap: 12px;
	margin: 12px 0;
	flex-wrap: wrap;
}

.agenda-item {
	margin: 16px 0;
	padding: 12px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.agenda-item h4 {
	margin: 0 0 8px;
}

.protocol-entry {
	margin: 8px 0;
	padding-left: 12px;
	border-left: 2px solid var(--color-border-dark);
}

.protocol-entry p {
	margin: 4px 0;
}

.meta {
	color: var(--color-text-maxcontrast);
	font-size: 12px;
	font-weight: normal;
}
</style>
