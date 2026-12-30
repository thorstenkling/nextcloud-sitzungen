<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { RouterView, useRouter } from 'vue-router'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationNew from '@nextcloud/vue/components/NcAppNavigationNew'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcDateTimePicker from '@nextcloud/vue/components/NcDateTimePicker'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { createMeeting, errorMessage, fetchMeetingTypes, toApiDateTime } from './api'
import type { MeetingType } from './api'
import { canManageTypes, filterMeetings, loadCurrentUser, loadMeetings, meetings, meetingsError } from './store'

const router = useRouter()

// Collapsible state of the four group items (expanded by default)
const plannedOpen = ref(true)
const activeOpen = ref(true)
const endedOpen = ref(true)
const approvedOpen = ref(true)

const plannedMeetings = computed(() => filterMeetings(meetings.value, 'planned'))
const activeMeetings = computed(() => filterMeetings(meetings.value, 'active'))
const endedMeetings = computed(() => filterMeetings(meetings.value, 'ended'))
const approvedMeetings = computed(() => filterMeetings(meetings.value, 'approved'))

// Create-meeting dialog
const createDialogOpen = ref(false)
const newStartDate = ref<Date | null>(null)
const newStartTime = ref<Date | null>(null)
const newTypeId = ref<number | null>(null)
const meetingTypes = ref<MeetingType[]>([])
const typesLoaded = ref(false)
const creating = ref(false)
const createError = ref<string | null>(null)

const selectedType = computed(() => meetingTypes.value.find((t) => t.id === newTypeId.value) ?? null)

// Preview of the generated meeting name: YYYYMMDD + type name
const generatedName = computed(() => {
	if (!newStartDate.value || !selectedType.value) {
		return null
	}
	const pad = (n: number) => String(n).padStart(2, '0')
	const d = newStartDate.value
	return `${d.getFullYear()}${pad(d.getMonth() + 1)}${pad(d.getDate())} ${selectedType.value.name}`
})

// Pre-fill the time picker with the type's default time when a type is chosen.
// The picker works in the browser timezone, so the Date is built from local
// components to display the stored wall time as-is.
watch(newTypeId, (id) => {
	const type = meetingTypes.value.find((t) => t.id === id)
	if (type?.defaultTime) {
		const [hours, minutes] = type.defaultTime.split(':').map(Number)
		newStartTime.value = new Date(1970, 0, 1, hours, minutes)
	}
})

function openCreateDialog() {
	createError.value = null
	newStartDate.value = null
	newStartTime.value = null
	newTypeId.value = null
	typesLoaded.value = false
	createDialogOpen.value = true
	fetchMeetingTypes()
		.then((types) => {
			meetingTypes.value = types
		})
		.catch(() => {
			meetingTypes.value = []
		})
		.finally(() => {
			typesLoaded.value = true
		})
}

async function submitCreate() {
	createError.value = null
	if (!newStartDate.value || !newStartTime.value || !newTypeId.value) {
		createError.value = 'Bitte Datum, Uhrzeit und Typ angeben.'
		return
	}
	creating.value = true
	try {
		const meeting = await createMeeting(toApiDateTime(newStartDate.value, newStartTime.value), newTypeId.value)
		createDialogOpen.value = false
		await loadMeetings()
		router.push({ name: 'meeting', params: { id: meeting.id } })
	} catch (e) {
		createError.value = errorMessage(e)
	} finally {
		creating.value = false
	}
}

onMounted(() => {
	loadMeetings()
	loadCurrentUser()
})
</script>

<template>
	<NcContent app-name="sitzungen">
		<NcAppNavigation aria-label="Sitzungen">
			<NcAppNavigationNew text="Neue Sitzung" @click="openCreateDialog" />
			<NcNoteCard v-if="meetingsError" type="error">
				{{ meetingsError }}
			</NcNoteCard>
			<template #list>
				<NcAppNavigationItem
					:open="plannedOpen"
					name="Geplante Sitzungen"
					icon="icon-calendar"
					:to="{ name: 'planned' }"
					:allow-collapse="plannedMeetings.length > 0"
					@update:open="plannedOpen = $event">
					<NcAppNavigationItem
						v-for="meeting in plannedMeetings"
						:key="meeting.id"
						:name="meeting.title"
						:to="{ name: 'meeting', params: { id: meeting.id } }" />
				</NcAppNavigationItem>
				<NcAppNavigationItem
					:open="activeOpen"
					name="Laufende Sitzungen"
					icon="icon-play"
					:to="{ name: 'active' }"
					:allow-collapse="activeMeetings.length > 0"
					@update:open="activeOpen = $event">
					<NcAppNavigationItem
						v-for="meeting in activeMeetings"
						:key="meeting.id"
						:name="meeting.title"
						:to="{ name: 'meeting', params: { id: meeting.id } }" />
				</NcAppNavigationItem>
				<NcAppNavigationItem
					:open="endedOpen"
					name="Beendete Sitzungen"
					icon="icon-history"
					:to="{ name: 'ended' }"
					:allow-collapse="endedMeetings.length > 0"
					@update:open="endedOpen = $event">
					<NcAppNavigationItem
						v-for="meeting in endedMeetings"
						:key="meeting.id"
						:name="meeting.title"
						:to="{ name: 'meeting', params: { id: meeting.id } }" />
				</NcAppNavigationItem>
				<NcAppNavigationItem
					:open="approvedOpen"
					name="Genehmigte Sitzungen"
					icon="icon-checkmark"
					:to="{ name: 'approved' }"
					:allow-collapse="approvedMeetings.length > 0"
					@update:open="approvedOpen = $event">
					<NcAppNavigationItem
						v-for="meeting in approvedMeetings"
						:key="meeting.id"
						:name="meeting.title"
						:to="{ name: 'meeting', params: { id: meeting.id } }" />
				</NcAppNavigationItem>
				<!-- divider between the Sitzungen groups and Beschlüsse -->
				<li class="app-navigation-divider" role="separator" />
				<NcAppNavigationItem
					name="Beschlüsse"
					icon="icon-file-text"
					:to="{ name: 'resolutions' }" />
			</template>
			<!-- bottom entry: meeting type configuration for chair group
				members (Vorstandsvorsitzende) and admins -->
			<template #footer>
				<NcAppNavigationItem
					v-if="canManageTypes()"
					name="Einstellungen"
					icon="icon-settings"
					:to="{ name: 'settings' }" />
			</template>
		</NcAppNavigation>
		<NcAppContent>
			<RouterView />
		</NcAppContent>

		<!-- NcDialog teleports to <body> by default, so it can live in the tree -->
		<NcDialog
			:open="createDialogOpen"
			name="Neue Sitzung"
			:close-on-click-outside="true"
			@update:open="createDialogOpen = $event">
			<form class="create-form" @submit.prevent="submitCreate">
				<NcNoteCard v-if="createError" type="error">
					{{ createError }}
				</NcNoteCard>
				<label class="select-label">
					Sitzungstype
					<select v-model="newTypeId" class="user-select" :disabled="creating || !meetingTypes.length">
						<option :value="null" disabled>
							Sitzungstype wählen …
						</option>
						<option v-for="t in meetingTypes" :key="t.id" :value="t.id">
							{{ t.name }}
						</option>
					</select>
				</label>
				<p v-if="typesLoaded && !meetingTypes.length" class="type-hint">
					Es sind noch keine Sitzungstypen angelegt. Bitte legen Sie zuerst einen Typ in den Einstellungen an.
				</p>
				<label class="datetime-label">
					Datum
					<NcDateTimePicker
						v-model="newStartDate"
						type="date"
						aria-label="Datum"
						:disabled="creating"
						append-to-body
						placeholder="Datum wählen" />
				</label>
				<label class="datetime-label">
					Uhrzeit
					<NcDateTimePicker
						v-model="newStartTime"
						type="time"
						aria-label="Uhrzeit"
						:disabled="creating"
						:minute-step="5"
						append-to-body
						placeholder="Uhrzeit wählen" />
				</label>
				<p v-if="generatedName" class="type-hint">
					Name der Sitzung: {{ generatedName }}
				</p>
				<p v-if="selectedType" class="type-hint">
					{{ selectedType.items.length }} Standard-Tagesordnungspunkt(e) werden übernommen<span v-if="selectedType.defaultLocation">, Ort: {{ selectedType.defaultLocation }}</span><span v-if="selectedType.defaultTime">, Beginn: {{ selectedType.defaultTime.slice(0, 5) }}</span>.
				</p>
				<NcButton
					variant="primary"
					type="submit"
					:disabled="creating || !newStartDate || !newStartTime || !newTypeId">
					Sitzung erstellen
				</NcButton>
			</form>
		</NcDialog>
	</NcContent>
</template>

<style scoped>
/* Divider line between the Sitzungen groups and the Beschlüsse entry */
.app-navigation-divider {
	height: 0;
	margin: 6px 12px;
	border-top: 1px solid var(--color-border-dark);
	list-style: none;
}

/* The component hardcodes overflow-y: scroll on the navigation body, which
   forces a permanently visible scrollbar. Show it only when the content
   actually overflows. The two-class selector out-specifies the component rule. */
:deep(.app-navigation .app-navigation__body) {
	overflow-y: auto;
}

/* The component sets height: 100% on the navigation list. Together with the
   body above it, that overflows the flex column and squeezes the body below
   its content height, causing a spurious scrollbar. Let the list take the
   remaining space instead and scroll internally when its content overflows. */
:deep(.app-navigation .app-navigation__content .app-navigation__list) {
	height: auto;
	flex: 1 1 auto;
	min-height: 0;
}

.create-form {
	display: flex;
	flex-direction: column;
	gap: 12px;
	min-width: 320px;
	/* NcDialog's content wrappers have no bottom padding */
	padding-bottom: 16px;
}

.datetime-label {
	display: flex;
	flex-direction: column;
	gap: 4px;
	font-size: 13px;
}

.datetime-label :deep(.dp__main) {
	width: 100%;
}

.select-label {
	display: flex;
	flex-direction: column;
	gap: 4px;
	font-weight: 500;
}

.user-select {
	padding: 6px 10px;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large);
	background: var(--color-main-background);
	color: var(--color-main-text);
	font-size: 14px;
	/* reset Nextcloud core server.css global select width */
	width: auto;
	min-height: 0;
}

.type-hint {
	margin: 0;
	font-size: 12px;
	color: var(--color-text-maxcontrast);
}
</style>
