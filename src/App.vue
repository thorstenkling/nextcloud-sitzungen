<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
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
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { createMeeting, errorMessage, fetchMeetingTypes, toApiDateTime } from './api'
import type { MeetingType } from './api'
import { filterMeetings, loadMeetings, meetings, meetingsError } from './store'

const router = useRouter()

// Collapsible state of the three group items (expanded by default)
const plannedOpen = ref(true)
const endedOpen = ref(true)
const approvedOpen = ref(true)

const plannedMeetings = computed(() => filterMeetings(meetings.value, 'planned'))
const endedMeetings = computed(() => filterMeetings(meetings.value, 'ended'))
const approvedMeetings = computed(() => filterMeetings(meetings.value, 'approved'))

// Create-meeting dialog
const createDialogOpen = ref(false)
const newTitle = ref('')
const newStartDate = ref<Date | null>(null)
const newTypeId = ref<number | null>(null)
const meetingTypes = ref<MeetingType[]>([])
const creating = ref(false)
const createError = ref<string | null>(null)

const selectedType = computed(() => meetingTypes.value.find((t) => t.id === newTypeId.value) ?? null)

function openCreateDialog() {
	createError.value = null
	newTitle.value = ''
	newStartDate.value = null
	newTypeId.value = null
	createDialogOpen.value = true
	fetchMeetingTypes()
		.then((types) => {
			meetingTypes.value = types
		})
		.catch(() => {
			meetingTypes.value = []
		})
}

async function submitCreate() {
	createError.value = null
	if (!newTitle.value.trim() || !newStartDate.value) {
		createError.value = 'Bitte Titel und Beginn angeben.'
		return
	}
	creating.value = true
	try {
		const meeting = await createMeeting(newTitle.value.trim(), toApiDateTime(newStartDate.value), newTypeId.value)
		createDialogOpen.value = false
		await loadMeetings()
		router.push({ name: 'meeting', params: { id: meeting.id } })
	} catch (e) {
		createError.value = errorMessage(e)
	} finally {
		creating.value = false
	}
}

onMounted(loadMeetings)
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
				<NcTextField v-model="newTitle" label="Titel" :disabled="creating" />
				<label class="datetime-label">
					Beginn
					<NcDateTimePicker
						v-model="newStartDate"
						type="datetime"
						aria-label="Beginn"
						:disabled="creating"
						placeholder="Datum und Uhrzeit wählen" />
				</label>
				<label v-if="meetingTypes.length" class="select-label">
					Typ (optional)
					<select v-model="newTypeId" class="user-select" :disabled="creating">
						<option :value="null">
							– kein Typ –
						</option>
						<option v-for="t in meetingTypes" :key="t.id" :value="t.id">
							{{ t.name }}
						</option>
					</select>
				</label>
				<p v-if="selectedType" class="type-hint">
					{{ selectedType.items.length }} Standard-Tagesordnungspunkt(e) werden übernommen<span v-if="selectedType.defaultLocation">, Ort: {{ selectedType.defaultLocation }}</span>.
				</p>
				<NcButton
					variant="primary"
					type="submit"
					:disabled="creating || !newTitle.trim() || !newStartDate">
					Sitzung erstellen
				</NcButton>
			</form>
		</NcDialog>
	</NcContent>
</template>

<style scoped>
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
	min-width: 300px;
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

.datetime-label {
	display: flex;
	flex-direction: column;
	gap: 4px;
	font-size: 13px;
}
</style>
