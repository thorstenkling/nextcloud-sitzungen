<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { errorMessage, fetchResolutions, searchResolutions } from '../api'
import type { ResolutionListItem, ResolutionResult } from '../api'

const resolutions = ref<ResolutionListItem[]>([])
const loading = ref(true)
const error = ref<string | null>(null)
const query = ref('')
// ids of the rows whose detail area is expanded
const expanded = ref<Record<number, boolean>>({})
let searchTimer: ReturnType<typeof setTimeout> | null = null

// client-side sorting of the displayed list; '' keeps the API order
const sortKey = ref<'' | 'title' | 'meeting' | 'date'>('')
const sortDir = ref<1 | -1>(1)

const resultLabels: Record<ResolutionResult, string> = {
	unanimous: 'Einstimmig angenommen',
	adopted: 'Angenommen',
	rejected: 'Abgelehnt',
}

function resultLabel(r: ResolutionListItem): string {
	return r.result !== null ? resultLabels[r.result] : '—'
}

// Meeting times are stored as naive wall time (the API tags them +00:00).
// Display the date as entered, without the time.
const dateFormat: Intl.DateTimeFormatOptions = {
	dateStyle: 'medium',
	timeZone: 'UTC',
}

const sortedResolutions = computed(() => {
	const key = sortKey.value
	if (key === '') {
		return resolutions.value
	}
	const dir = sortDir.value
	return [...resolutions.value].sort((a, b) => {
		if (key === 'title') {
			return a.title.localeCompare(b.title, 'de') * dir
		}
		if (key === 'meeting') {
			return a.meetingTitle.localeCompare(b.meetingTitle, 'de') * dir
		}
		// date: ISO strings compare chronologically; missing dates last
		if (!a.meetingDate && !b.meetingDate) {
			return 0
		}
		if (!a.meetingDate) {
			return 1
		}
		if (!b.meetingDate) {
			return -1
		}
		const cmp = a.meetingDate < b.meetingDate ? -1 : a.meetingDate > b.meetingDate ? 1 : 0
		return cmp * dir
	})
})

function toggleSort(key: 'title' | 'meeting' | 'date') {
	if (sortKey.value === key) {
		sortDir.value = sortDir.value === 1 ? -1 : 1
	} else {
		sortKey.value = key
		sortDir.value = 1
	}
}

function ariaSort(key: 'title' | 'meeting' | 'date'): 'ascending' | 'descending' | 'none' {
	if (sortKey.value !== key) {
		return 'none'
	}
	return sortDir.value === 1 ? 'ascending' : 'descending'
}

async function load() {
	loading.value = true
	error.value = null
	try {
		const q = query.value.trim()
		resolutions.value = q === '' ? await fetchResolutions() : await searchResolutions(q)
	} catch (e) {
		error.value = errorMessage(e)
		resolutions.value = []
	} finally {
		loading.value = false
	}
}

// debounced search while typing; an emptied field reloads the full list
function onQueryInput() {
	if (searchTimer !== null) {
		clearTimeout(searchTimer)
	}
	searchTimer = setTimeout(() => {
		load()
	}, 300)
}

function toggleExpand(id: number) {
	expanded.value[id] = !expanded.value[id]
}

// "TOP 3: Titel" of the resolution's agenda item; '–' when the item
// was deleted (item deletion does not cascade to resolutions)
function topLabel(r: ResolutionListItem): string {
	if (r.agendaItemPosition === null || r.agendaItemTitle === null) {
		return '–'
	}
	return `TOP ${r.agendaItemPosition + 1}: ${r.agendaItemTitle}`
}

onMounted(load)
</script>

<template>
	<div class="resolutions-view">
		<h2>Beschlüsse</h2>

		<NcNoteCard v-if="error" type="error">
			{{ error }}
		</NcNoteCard>

		<input
			v-model="query"
			class="resolution-search"
			type="text"
			placeholder="Beschlüsse durchsuchen …"
			aria-label="Beschlüsse durchsuchen"
			@input="onQueryInput">

		<div v-if="loading" class="detail-loading">
			<NcLoadingIcon :size="32" />
			Beschlüsse werden geladen …
		</div>

		<template v-else>
			<table v-if="resolutions.length" class="resolutions-table">
				<thead>
					<tr>
						<th class="expand-column" />
						<th
							class="sortable"
							:aria-sort="ariaSort('title')"
							@click="toggleSort('title')">
							Titel
							<span class="sort-indicator" :class="{ active: sortKey === 'title', desc: sortKey === 'title' && sortDir === -1 }">
								<svg width="10"
									height="10"
									viewBox="0 0 24 24"
									fill="currentColor"
									aria-hidden="true">
									<path d="M12 8l-6 6 1.41 1.41L12 10.83l4.59 4.58L18 14z" />
								</svg>
							</span>
						</th>
						<th
							class="sortable"
							:aria-sort="ariaSort('meeting')"
							@click="toggleSort('meeting')">
							Sitzung
							<span class="sort-indicator" :class="{ active: sortKey === 'meeting', desc: sortKey === 'meeting' && sortDir === -1 }">
								<svg width="10"
									height="10"
									viewBox="0 0 24 24"
									fill="currentColor"
									aria-hidden="true">
									<path d="M12 8l-6 6 1.41 1.41L12 10.83l4.59 4.58L18 14z" />
								</svg>
							</span>
						</th>
						<th
							class="sortable"
							:aria-sort="ariaSort('date')"
							@click="toggleSort('date')">
							Datum
							<span class="sort-indicator" :class="{ active: sortKey === 'date', desc: sortKey === 'date' && sortDir === -1 }">
								<svg width="10"
									height="10"
									viewBox="0 0 24 24"
									fill="currentColor"
									aria-hidden="true">
									<path d="M12 8l-6 6 1.41 1.41L12 10.83l4.59 4.58L18 14z" />
								</svg>
							</span>
						</th>
					</tr>
				</thead>
				<tbody v-for="r in sortedResolutions" :key="r.id">
					<tr class="resolution-row" @click="toggleExpand(r.id)">
						<td class="expand-column">
							<button
								type="button"
								class="expand-btn"
								:class="{ expanded: expanded[r.id] }"
								:title="expanded[r.id] ? 'Details einklappen' : 'Details ausklappen'"
								:aria-label="`Details zu ${r.title} ein/ausklappen`"
								@click.stop="toggleExpand(r.id)">
								<svg width="12"
									height="12"
									viewBox="0 0 24 24"
									fill="currentColor"
									aria-hidden="true">
									<path d="M8.59 16.59 13.17 12 8.59 7.41 10 6l6 6-6 6z" />
								</svg>
							</button>
						</td>
						<td>{{ r.title }}</td>
						<td>{{ r.meetingTitle }}</td>
						<td>
							<NcDateTime
								v-if="r.meetingDate"
								:timestamp="new Date(r.meetingDate)"
								:relative-time="false"
								:format="dateFormat" />
							<template v-else>
								–
							</template>
						</td>
					</tr>
					<tr v-if="expanded[r.id]" class="resolution-detail-row">
						<td class="expand-column" />
						<td colspan="3">
							<dl class="resolution-detail">
								<dt>Beschreibung</dt>
								<dd>{{ r.description ?? '–' }}</dd>
								<dt>Ergebnis</dt>
								<dd>{{ resultLabel(r) }}</dd>
								<dt>Sitzung</dt>
								<dd>
									<RouterLink
										class="meeting-link"
										:to="{ name: 'meeting', params: { id: r.meetingId } }">
										{{ r.meetingTitle }}
									</RouterLink>
								</dd>
								<dt>TOP</dt>
								<dd>{{ topLabel(r) }}</dd>
							</dl>
						</td>
					</tr>
				</tbody>
			</table>
			<p v-else>
				{{ query.trim() === '' ? 'Keine Beschlüsse vorhanden.' : 'Keine Beschlüsse gefunden.' }}
			</p>
		</template>
	</div>
</template>

<style scoped>
.resolutions-view {
	padding: 16px;
	max-width: 800px;
}

.detail-loading {
	display: flex;
	align-items: center;
	gap: 8px;
	margin: 16px 0;
}

.resolution-search {
	padding: 6px 10px;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large);
	background: var(--color-main-background);
	color: var(--color-main-text);
	font-size: 14px;
	margin: 0 0 12px;
	/* reset Nextcloud core server.css global input width/min-height */
	width: 100%;
	max-width: 400px;
	min-height: 0;
}

.resolutions-table {
	width: 100%;
	border-collapse: collapse;
	margin: 16px 0;
}

.resolutions-table th,
.resolutions-table td {
	text-align: left;
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
}

th.sortable {
	cursor: pointer;
	user-select: none;
	white-space: nowrap;
}

th.sortable:hover {
	color: var(--color-primary);
}

.sort-indicator {
	display: inline-flex;
	vertical-align: middle;
	margin-left: 4px;
	opacity: 0.3;
}

.sort-indicator.active {
	opacity: 1;
	color: var(--color-primary);
}

.sort-indicator.desc svg {
	transform: rotate(180deg);
}

.expand-column {
	width: 28px;
	padding-right: 0 !important;
}

.resolution-row {
	cursor: pointer;
}

.resolution-row:hover {
	background: var(--color-background-hover);
}

.expand-btn {
	display: flex;
	align-items: center;
	justify-content: center;
	background: none;
	border: none;
	padding: 4px;
	border-radius: var(--border-radius-large);
	color: var(--color-text-maxcontrast);
	cursor: pointer;
	/* reset Nextcloud core server.css global button width/min-height */
	width: auto;
	min-height: 0;
}

.expand-btn:hover {
	background: var(--color-background-dark);
	color: var(--color-main-text);
}

.expand-btn svg {
	transition: transform 0.15s ease;
}

.expand-btn.expanded svg {
	transform: rotate(90deg);
}

.resolution-detail-row td {
	background: var(--color-background-hover);
}

.resolution-detail {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 6px 20px;
	margin: 4px 0;
}

.resolution-detail dt {
	font-weight: bold;
	/* reset Nextcloud core server.css global dt/dd styles */
	display: block;
	width: auto;
	white-space: normal;
	text-align: start;
	padding: 0;
}

.resolution-detail dd {
	margin: 0;
	min-width: 0;
	display: block;
	padding: 0;
	white-space: pre-wrap;
}

.meeting-link {
	color: var(--color-primary);
	text-decoration: none;
}

.meeting-link:hover {
	text-decoration: underline;
}
</style>
