<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcDateTimePicker from '@nextcloud/vue/components/NcDateTimePicker'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { generateUrl } from '@nextcloud/router'
import {
	addAgendaItem,
	addParticipant,
	acquireDetailsLock,
	approveMeeting,
	createProtocolEntry,
	createResolution,
	deleteAgendaItem,
	deleteMeeting,
	deleteProtocolEntry,
	deleteResolution,
	endMeeting,
	errorMessage,
	fetchChairGroupUsers,
	fetchMemberGroupUsers,
	fetchMeeting,
	finalizeAgenda,
	forceDetailsLock,
	lockFromError,
	releaseDetailsLock,
	removeParticipant,
	reorderAgendaItems,
	sendAgenda,
	setChair,
	setLocation,
	setMeetingStartDate,
	setMinuteTaker,
	startMeeting,
	toApiDateTime,
	updateAgendaItem,
	updateAgendaItemDetails,
	updateProtocolEntry,
	updateResolution,
	uploadAgendaItemImage,
	uploadProtocolEntryImage,
} from '../api'
import type { AgendaItem, ChairGroupUser, DetailsLock, MemberGroupUser, MeetingDetails, Participant, ResolutionResult } from '../api'
import ProtocolEditor from '../components/ProtocolEditor.vue'
import { loadMeetings, meetingGroup } from '../store'

const route = useRoute()
const router = useRouter()

const details = ref<MeetingDetails | null>(null)
const loading = ref(true)
const error = ref<string | null>(null)
const actionError = ref<string | null>(null)
const busy = ref<string | null>(null)

// Local working copy of the agenda items (drag & drop reorders this array
// optimistically, then persists the new order to the server).
const items = ref<AgendaItem[]>([])
const chairGroupUsers = ref<ChairGroupUser[]>([])
const memberGroupUsers = ref<MemberGroupUser[]>([])

const newItemTitle = ref('')
const newItemInput = ref<HTMLInputElement | null>(null)
const locationDraft = ref('')
// Beginn date/time drafts for the header pickers (planned meetings only)
const startDateDraft = ref<Date | null>(null)
const startTimeDraft = ref<Date | null>(null)

// Drag & drop state: a row becomes draggable only while its handle is held.
const dragArmed = ref<number | null>(null)
const dragIndex = ref<number | null>(null)
const overIndex = ref<number | null>(null)

const statusLabels: Record<string, string> = {
	planned: 'Geplant',
	active: 'Laufend',
	ended: 'Beendet',
}

const groupLabels: Record<string, string> = {
	planned: 'Geplante Sitzungen',
	active: 'Laufende Sitzungen',
	ended: 'Beendete Sitzungen',
	approved: 'Genehmigte Sitzungen',
}

function meetingId(): number {
	return Number(route.params.id)
}

// Entered wall times (start date) are stored naively (the API tags them
// +00:00). Display them as entered, formatted in the user's Nextcloud
// locale, instead of converting them to a timezone.
const dateTimeFormat: Intl.DateTimeFormatOptions = {
	dateStyle: 'medium',
	timeStyle: 'short',
	timeZone: 'UTC',
}

// Server-recorded timestamps (createdAt, startedAt, participant and item
// times) are real UTC instants. Display them in the viewing user's
// Nextcloud timezone — the same source the PDF export uses.
const instantFormat = computed<Intl.DateTimeFormatOptions>(() => ({
	dateStyle: 'medium',
	timeStyle: 'short',
	timeZone: details.value?.permissions.timezone || 'UTC',
}))

const isChair = computed(() => details.value?.permissions.isChair ?? false)

const isPlanned = computed(() => details.value?.meeting.status === 'planned')

// Once the protocol is approved the whole meeting is read-only
const isApproved = computed(() => details.value?.meeting.protocolStatus === 'approved')

// The Schriftführer (minute-taker) may edit TOP titles and details once
// the meeting has started (active or ended), even after the agenda was
// finalized; approved protocols stay read-only for everyone.
const isMinuteTaker = computed(() => {
	const d = details.value
	return d !== null && d.meeting.minuteTaker === d.permissions.userId
})
const meetingStarted = computed(() => {
	const status = details.value?.meeting.status
	return status === 'active' || status === 'ended'
})
const minuteTakerEdit = computed(() => isMinuteTaker.value && meetingStarted.value && !isApproved.value)

// The Vorsitzender (chair group) and the Schriftführer of the meeting
// share several management permissions: resolutions, attendance,
// finalizing the agenda and ending the meeting.
const isChairOrMinuteTaker = computed(() => {
	const d = details.value
	if (d === null) {
		return false
	}
	return d.permissions.isChair
		|| (d.permissions.isBoardMember && d.meeting.minuteTaker === d.permissions.userId)
})

// While a meeting is running, attendance and agenda items stay hidden
// until Leitung der Sitzung and Schriftführer are both set
const rolesMissing = computed(() => {
	const m = details.value?.meeting
	return m?.status === 'active' && (!m.chair || !m.minuteTaker)
})

// Only planned meetings can be moved to a new date/time (chair only,
// mirroring the backend)
const canEditStartDate = computed(() => isChair.value && !isApproved.value && isPlanned.value)

// Display status: an approved protocol wins over the workflow status
const statusLabel = computed(() => {
	const m = details.value?.meeting
	if (!m) {
		return ''
	}
	if (m.protocolStatus === 'approved') {
		return 'Genehmigt'
	}
	return statusLabels[m.status] ?? m.status
})

// Once the agenda is finalized (Tagesordnung finalisieren) it is read-only
const agendaReadOnly = computed(() => details.value?.meeting.agendaFinalized ?? false)

// Attendance rows: all unique users of both configured board groups
// (Vorstandsmitglieder and Vorstandsvorsitzende)
const attendanceByUser = computed(() => {
	const map = new Map<string, Participant>()
	for (const p of details.value?.participants ?? []) {
		map.set(p.userId, p)
	}
	return map
})

const attendanceUsers = computed(() => {
	const seen = new Set<string>()
	const users: MemberGroupUser[] = []
	for (const user of [...memberGroupUsers.value, ...chairGroupUsers.value]) {
		if (!seen.has(user.userId)) {
			seen.add(user.userId)
			users.push(user)
		}
	}
	return users
})

const attendanceRows = computed(() => attendanceUsers.value.map((user) => ({
	user,
	participant: attendanceByUser.value.get(user.userId) ?? null,
})))

// Protocol rich text: one draft per agenda item, saved debounced after
// typing stops. Drafts are kept across background reloads so in-progress
// text is never clobbered; entry ids/authors sync from the server.
const protocolDrafts = ref<Record<number, string>>({})
// Ids of items whose protocol draft was edited locally and not yet saved.
// Only these drafts survive background reloads; untouched drafts follow
// the server state (e.g. entries created by finalizing the agenda).
const protocolDirty = new Set<number>()
const protocolEntryIds = ref<Record<number, number>>({})
const protocolEntryAuthors = ref<Record<number, string>>({})
const protocolSaveTimers = new Map<number, ReturnType<typeof setTimeout>>()

function syncProtocolState() {
	for (const item of items.value) {
		const entry = item.protocolEntries?.[0]
		if (entry !== undefined) {
			protocolEntryIds.value[item.id] = entry.id
			protocolEntryAuthors.value[item.id] = entry.author
		}
		if (protocolDrafts.value[item.id] === undefined || !protocolDirty.has(item.id)) {
			protocolDrafts.value[item.id] = entry?.content ?? ''
		}
	}
}

// Any board member may create an entry; editing an existing one is limited
// to its author, the minute-taker and the chair (mirrors the backend).
function canEditProtocol(item: AgendaItem): boolean {
	const d = details.value
	if (!d || isApproved.value) {
		return false
	}
	if (protocolEntryIds.value[item.id] === undefined) {
		return true
	}
	const userId = d.permissions.userId
	return isChair.value
		|| d.meeting.minuteTaker === userId
		|| protocolEntryAuthors.value[item.id] === userId
}

async function saveProtocol(item: AgendaItem) {
	protocolSaveTimers.delete(item.id)
	const html = (protocolDrafts.value[item.id] ?? '').trim()
	const entryId = protocolEntryIds.value[item.id]
	// strip tags to detect an emptied editor; an entry that only
	// contains an image is not empty
	const isEmpty = html.replace(/<[^>]*>/g, '').trim() === '' && !/<img[\s>]/i.test(html)
	if (isEmpty) {
		if (entryId !== undefined) {
			await deleteProtocolEntry(entryId)
			delete protocolEntryIds.value[item.id]
			delete protocolEntryAuthors.value[item.id]
		}
		protocolDirty.delete(item.id)
		return
	}
	if (entryId !== undefined) {
		await updateProtocolEntry(entryId, html)
	} else {
		const entry = await createProtocolEntry(item.id, html)
		protocolEntryIds.value[item.id] = entry.id
		protocolEntryAuthors.value[item.id] = entry.author
	}
	protocolDirty.delete(item.id)
	actionError.value = null
}

// Protocol editor events: typing updates the draft and restarts the
// debounced save; leaving the editor saves pending changes immediately.
function onProtocolUpdate(item: AgendaItem, html: string) {
	protocolDirty.add(item.id)
	protocolDrafts.value[item.id] = html
	const pending = protocolSaveTimers.get(item.id)
	if (pending !== undefined) {
		clearTimeout(pending)
	}
	protocolSaveTimers.set(item.id, setTimeout(() => {
		saveProtocol(item).catch((e: unknown) => {
			actionError.value = errorMessage(e)
		})
	}, 1000))
}

function onProtocolSave(item: AgendaItem) {
	const pending = protocolSaveTimers.get(item.id)
	if (pending !== undefined) {
		clearTimeout(pending)
		protocolSaveTimers.delete(item.id)
		saveProtocol(item).catch((e: unknown) => {
			actionError.value = errorMessage(e)
		})
	}
}

/**
 * Ensures a protocol entry exists for the item and returns its id.
 * Needed before the first image upload: the upload endpoint requires
 * an existing entry, so new entries are created on demand.
 *
 * @param {AgendaItem} item the agenda item
 * @return {Promise<number>} the protocol entry id
 */
async function ensureProtocolEntry(item: AgendaItem): Promise<number> {
	const existing = protocolEntryIds.value[item.id]
	if (existing !== undefined) {
		return existing
	}
	const html = (protocolDrafts.value[item.id] ?? '').trim()
	const entry = await createProtocolEntry(item.id, html === '' ? '<p></p>' : html)
	protocolEntryIds.value[item.id] = entry.id
	protocolEntryAuthors.value[item.id] = entry.author
	return entry.id
}

// Beschluss (resolution): at most one per agenda item, edited inline under
// the protocol editor. Like the protocol drafts, local state survives
// background reloads so in-progress input is never clobbered; the
// resolution id and the checkbox sync from the server.
interface ResolutionDraft {
	title: string
	description: string
	result: '' | ResolutionResult
}

const resolutionChecked = ref<Record<number, boolean>>({})
const resolutionIds = ref<Record<number, number>>({})
const resolutionDrafts = ref<Record<number, ResolutionDraft>>({})
const resolutionSaveTimers = new Map<number, ReturnType<typeof setTimeout>>()

function resolutionDraft(item: AgendaItem): ResolutionDraft {
	if (resolutionDrafts.value[item.id] === undefined) {
		resolutionDrafts.value[item.id] = { title: '', description: '', result: '' }
	}
	return resolutionDrafts.value[item.id]
}

function syncResolutionState() {
	for (const item of items.value) {
		const r = item.resolution ?? null
		if (r !== null) {
			resolutionIds.value[item.id] = r.id
			resolutionChecked.value[item.id] = true
			if (resolutionDrafts.value[item.id] === undefined) {
				resolutionDrafts.value[item.id] = {
					title: r.title,
					description: r.description ?? '',
					result: r.result ?? '',
				}
			}
		} else {
			delete resolutionIds.value[item.id]
			if (resolutionDrafts.value[item.id] === undefined) {
				resolutionDrafts.value[item.id] = { title: '', description: '', result: '' }
				resolutionChecked.value[item.id] = false
			}
		}
	}
}

// All three fields are mandatory: the resolution is stored as soon as
// they are filled and updated on every later change.
function resolutionComplete(item: AgendaItem): boolean {
	const d = resolutionDrafts.value[item.id]
	return d !== undefined && d.title.trim() !== '' && d.description.trim() !== '' && d.result !== ''
}

async function saveResolution(item: AgendaItem) {
	resolutionSaveTimers.delete(item.id)
	if (!resolutionComplete(item) || isApproved.value) {
		return
	}
	const d = resolutionDrafts.value[item.id]
	const title = d.title.trim()
	const description = d.description.trim()
	const result = d.result as ResolutionResult
	const id = resolutionIds.value[item.id]
	if (id !== undefined) {
		await updateResolution(id, title, description, result)
	} else {
		const r = await createResolution(item.id, title, description, result)
		resolutionIds.value[item.id] = r.id
	}
	actionError.value = null
}

// Typing updates the draft and restarts the debounced save; leaving a
// field or changing the result saves pending changes immediately.
function onResolutionInput(item: AgendaItem) {
	const pending = resolutionSaveTimers.get(item.id)
	if (pending !== undefined) {
		clearTimeout(pending)
	}
	resolutionSaveTimers.set(item.id, setTimeout(() => {
		saveResolution(item).catch((e: unknown) => {
			actionError.value = errorMessage(e)
		})
	}, 1000))
}

function onResolutionBlur(item: AgendaItem) {
	const pending = resolutionSaveTimers.get(item.id)
	if (pending !== undefined) {
		clearTimeout(pending)
		resolutionSaveTimers.delete(item.id)
		saveResolution(item).catch((e: unknown) => {
			actionError.value = errorMessage(e)
		})
	}
}

function onResolutionResultChange(item: AgendaItem) {
	const pending = resolutionSaveTimers.get(item.id)
	if (pending !== undefined) {
		clearTimeout(pending)
		resolutionSaveTimers.delete(item.id)
	}
	saveResolution(item).catch((e: unknown) => {
		actionError.value = errorMessage(e)
	})
}

const resolutionDeleteDialogOpen = ref(false)
const pendingResolutionDelete = ref<AgendaItem | null>(null)

function onResolutionToggle(item: AgendaItem, event: Event) {
	const checkbox = event.target as HTMLInputElement
	if (checkbox.checked) {
		resolutionChecked.value[item.id] = true
		resolutionDraft(item)
		return
	}
	if (resolutionIds.value[item.id] === undefined) {
		// never stored: discard the local draft
		resolutionChecked.value[item.id] = false
		resolutionDrafts.value[item.id] = { title: '', description: '', result: '' }
		return
	}
	// stored resolution: keep the checkbox checked while the
	// deletion confirmation dialog is open
	checkbox.checked = true
	pendingResolutionDelete.value = item
	resolutionDeleteDialogOpen.value = true
}

function cancelResolutionDelete() {
	resolutionDeleteDialogOpen.value = false
	pendingResolutionDelete.value = null
}

async function confirmResolutionDelete() {
	const item = pendingResolutionDelete.value
	resolutionDeleteDialogOpen.value = false
	pendingResolutionDelete.value = null
	if (item === null) {
		return
	}
	const id = resolutionIds.value[item.id]
	resolutionChecked.value[item.id] = false
	if (id === undefined) {
		return
	}
	await runAction('deleteResolution', async () => {
		await deleteResolution(id)
		delete resolutionIds.value[item.id]
		resolutionDrafts.value[item.id] = { title: '', description: '', result: '' }
	})
}

const groupRoute = computed(() => {
	const m = details.value?.meeting
	return { name: m ? meetingGroup(m) : 'planned' }
})

const groupLabel = computed(() => {
	const m = details.value?.meeting
	return groupLabels[m ? meetingGroup(m) : 'planned']
})

function userDisplay(userId: string | null): string {
	if (!userId) {
		return '–'
	}
	const user = [...chairGroupUsers.value, ...memberGroupUsers.value].find((u) => u.userId === userId)
	return user ? user.displayName : userId
}

// Dropdown options: all board members (both configured groups), plus the
// currently assigned user in case they are in neither group (so the
// select shows the value).
function optionsFor(current: string | null): ChairGroupUser[] {
	const list = [...chairGroupUsers.value]
	for (const user of memberGroupUsers.value) {
		if (!list.some((u) => u.userId === user.userId)) {
			list.push(user)
		}
	}
	if (current && !list.some((u) => u.userId === current)) {
		list.unshift({ userId: current, displayName: userDisplay(current) })
	}
	return list
}

function canDelete(item: AgendaItem): boolean {
	if (agendaReadOnly.value || isApproved.value) {
		return false
	}
	return isChairOrMinuteTaker.value || item.createdBy === details.value?.permissions.userId
}

// Title editing: like deletion, but the Schriftführer may also rename
// TOPs in started meetings (minuteTakerEdit). Deletion is allowed for
// the chair, the Schriftführer and the item's creator.
function canEditTitle(item: AgendaItem): boolean {
	if (isApproved.value) {
		return false
	}
	if (minuteTakerEdit.value) {
		return true
	}
	return canDelete(item)
}

// Line item details (rich text): shown/hidden per TOP via the eye
// toggle. Drafts are kept across background reloads so in-progress
// text is never clobbered; saves are debounced and happen on blur.
const openDetails = ref<Record<number, boolean>>({})
const detailsDrafts = ref<Record<number, string>>({})
const detailsSaveTimers = new Map<number, ReturnType<typeof setTimeout>>()

// Details are part of the Tagesordnung: once the meeting has started
// (or the agenda is finalized/approved) they are hidden and the toggle
// becomes inoperable — except for the Schriftführer, who may edit
// titles and details in started meetings (minuteTakerEdit).
const detailsLocked = computed(() => {
	if (isApproved.value) {
		return true
	}
	if (minuteTakerEdit.value) {
		return false
	}
	return !isPlanned.value || agendaReadOnly.value
})

function detailsHtml(item: AgendaItem): string {
	return detailsDrafts.value[item.id] ?? item.details ?? ''
}

// Details may be edited by any board member while the agenda is
// editable (meeting preparation), regardless of who created the TOP.
// In started meetings only the Schriftführer keeps access
// (minuteTakerEdit keeps detailsLocked false for them).
function canEditDetailsPermission(): boolean {
	if (detailsLocked.value) {
		return false
	}
	return details.value?.permissions.isBoardMember ?? false
}

// Editing is additionally blocked while another user holds the lock.
function canEditDetails(item: AgendaItem): boolean {
	return canEditDetailsPermission() && detailsLocks.value[item.id] === undefined
}

function toggleDetails(item: AgendaItem) {
	if (detailsLocked.value) {
		return
	}
	openDetails.value[item.id] = !openDetails.value[item.id]
	if (openDetails.value[item.id]) {
		if (detailsDrafts.value[item.id] === undefined) {
			detailsDrafts.value[item.id] = item.details ?? ''
		}
		void acquireLock(item)
	} else {
		releaseLock(item.id)
	}
}

async function saveDetails(item: AgendaItem) {
	detailsSaveTimers.delete(item.id)
	const html = (detailsDrafts.value[item.id] ?? '').trim()
	// strip tags to detect an emptied editor; content that only
	// contains an image is not empty
	const isEmpty = html.replace(/<[^>]*>/g, '').trim() === '' && !/<img[\s>]/i.test(html)
	try {
		const updated = await updateAgendaItemDetails(item.id, isEmpty ? '' : html)
		item.details = updated.details
		actionError.value = null
	} catch (e) {
		const lock = lockFromError(e)
		if (lock !== null) {
			// lock taken by another user (e.g. force-kicked): show the
			// lock notice instead of a generic error
			detailsLocks.value[item.id] = lock
			ownDetailsLocks.delete(item.id)
		} else {
			actionError.value = errorMessage(e)
		}
	}
}

function onDetailsUpdate(item: AgendaItem, html: string) {
	detailsDrafts.value[item.id] = html
	const pending = detailsSaveTimers.get(item.id)
	if (pending !== undefined) {
		clearTimeout(pending)
	}
	detailsSaveTimers.set(item.id, setTimeout(() => {
		saveDetails(item)
	}, 1000))
}

function onDetailsSave(item: AgendaItem) {
	const pending = detailsSaveTimers.get(item.id)
	if (pending !== undefined) {
		clearTimeout(pending)
		detailsSaveTimers.delete(item.id)
		saveDetails(item)
	}
}

// Finalizing copies the item details into protocol entries on the
// server, so pending details saves must reach the server first.
async function finalizeAgendaWithFlush() {
	for (const [itemId, timer] of [...detailsSaveTimers.entries()]) {
		clearTimeout(timer)
		detailsSaveTimers.delete(itemId)
		const item = items.value.find((i) => i.id === itemId)
		if (item !== undefined) {
			await saveDetails(item)
		}
	}
	await runAction('finalize', () => finalizeAgenda(meetingId()))
}

// --- Details edit locks ---
// Locks held by OTHER users, synced from the server and from 409
// conflict responses. Own locks are tracked in ownDetailsLocks and
// renewed by a heartbeat while the details editor is open.
const detailsLocks = ref<Record<number, DetailsLock>>({})
const ownDetailsLocks = new Set<number>()
let detailsLockHeartbeat: ReturnType<typeof setInterval> | null = null

function syncDetailsLockState() {
	const userId = details.value?.permissions.userId
	for (const item of items.value) {
		const lock = item.detailsLock
		if (lock !== undefined && lock !== null && lock.lockedBy !== userId) {
			detailsLocks.value[item.id] = lock
		} else {
			delete detailsLocks.value[item.id]
		}
	}
}

async function acquireLock(item: AgendaItem) {
	if (!canEditDetailsPermission()) {
		return
	}
	try {
		await acquireDetailsLock(item.id)
		ownDetailsLocks.add(item.id)
		delete detailsLocks.value[item.id]
	} catch (e) {
		const lock = lockFromError(e)
		if (lock !== null) {
			detailsLocks.value[item.id] = lock
		} else {
			actionError.value = errorMessage(e)
		}
	}
}

function releaseLock(itemId: number) {
	if (ownDetailsLocks.has(itemId)) {
		ownDetailsLocks.delete(itemId)
		void releaseDetailsLock(itemId).catch(() => undefined)
	}
}

function releaseAllLocks() {
	for (const itemId of [...ownDetailsLocks]) {
		releaseLock(itemId)
	}
}

async function forceLock(item: AgendaItem) {
	try {
		await forceDetailsLock(item.id)
		ownDetailsLocks.add(item.id)
		delete detailsLocks.value[item.id]
		// discard the stale local draft and reload so the editor shows
		// the last saved server state
		delete detailsDrafts.value[item.id]
		await load(true)
		if (openDetails.value[item.id] && detailsDrafts.value[item.id] === undefined) {
			detailsDrafts.value[item.id] = items.value.find((i) => i.id === item.id)?.details ?? ''
		}
	} catch (e) {
		actionError.value = errorMessage(e)
	}
}

// Renews the own locks of all open details editors; a 409 means
// another user force-took the lock.
function renewLocks() {
	for (const itemId of [...ownDetailsLocks]) {
		if (!openDetails.value[itemId]) {
			ownDetailsLocks.delete(itemId)
			continue
		}
		void acquireDetailsLock(itemId).catch((e: unknown) => {
			const lock = lockFromError(e)
			if (lock !== null) {
				ownDetailsLocks.delete(itemId)
				detailsLocks.value[itemId] = lock
			}
		})
	}
}

// Meeting deletion: creator or chair, only while the meeting is still
// planned, and never once the protocol is approved
const canDeleteMeeting = computed(() => {
	const d = details.value
	if (!d || d.meeting.status !== 'planned' || d.meeting.protocolStatus === 'approved') {
		return false
	}
	return isChair.value || d.meeting.createdBy === d.permissions.userId
})

// The action section is only rendered when at least one button applies;
// inapplicable buttons are hidden instead of shown disabled.
const hasActions = computed(() => {
	const d = details.value
	if (!d) {
		return false
	}
	if (canDeleteMeeting.value) {
		return true
	}
	if (isApproved.value && d.meeting.protocolPdfAvailable) {
		return true
	}
	return isChair.value && !isApproved.value
})

// Direct link to the stored protocol PDF (streamed by the backend, so it
// works for every board member, not only the approving user)
const protocolPdfUrl = computed(() => generateUrl(`/apps/sitzungen/api/v1/meetings/${meetingId()}/pdf`))

// Path of the PDF created by the last approval, shown as confirmation
// with a direct link to the file in the user's files
const approvedPdfPath = ref<string | null>(null)
const approvedPdfFileId = ref<number | null>(null)

const approvedPdfUrl = computed(() => (approvedPdfFileId.value === null
	? null
	: generateUrl('/f/' + approvedPdfFileId.value)))

async function approve() {
	approvedPdfPath.value = null
	approvedPdfFileId.value = null
	await runAction('approve', async () => {
		const result = await approveMeeting(meetingId())
		approvedPdfPath.value = result.pdfPath
		approvedPdfFileId.value = result.pdfFileId
	})
}

const deleteDialogOpen = ref(false)

const endDialogOpen = ref(false)

async function confirmEndMeeting() {
	endDialogOpen.value = false
	await runAction('end', () => endMeeting(meetingId()))
}

async function confirmDeleteMeeting() {
	deleteDialogOpen.value = false
	actionError.value = null
	busy.value = 'deleteMeeting'
	try {
		await deleteMeeting(meetingId())
		await loadMeetings()
		router.push(groupRoute.value)
	} catch (e) {
		actionError.value = errorMessage(e)
	} finally {
		busy.value = null
	}
}

// Inline title editing, same authorization as deletion (creator or chair)
const editingItemId = ref<number | null>(null)
const editingTitle = ref('')

async function startEdit(item: AgendaItem) {
	editingItemId.value = item.id
	editingTitle.value = item.title
	await nextTick()
	const input = document.querySelector<HTMLInputElement>('.agenda-edit-input')
	input?.focus()
	input?.select()
}

function cancelEdit() {
	editingItemId.value = null
	editingTitle.value = ''
}

async function saveEdit(item: AgendaItem) {
	if (editingItemId.value !== item.id || busy.value !== null) {
		return
	}
	const title = editingTitle.value.trim()
	if (!title || title === item.title) {
		cancelEdit()
		return
	}
	cancelEdit()
	await runAction('editItem', () => updateAgendaItem(item.id, title))
}

async function load(silent = false) {
	if (!silent) {
		loading.value = true
		error.value = null
	}
	try {
		const d = await fetchMeeting(meetingId())
		details.value = d
		items.value = d.items
		syncProtocolState()
		syncResolutionState()
		syncDetailsLockState()
		locationDraft.value = d.meeting.location ?? ''
		syncStartDrafts()
	} catch (e) {
		if (!silent) {
			error.value = errorMessage(e)
			details.value = null
		}
	} finally {
		if (!silent) {
			loading.value = false
		}
	}
}

async function loadChairGroupUsers() {
	try {
		chairGroupUsers.value = await fetchChairGroupUsers()
	} catch (e) {
		actionError.value = errorMessage(e)
	}
}

async function loadMemberGroupUsers() {
	try {
		memberGroupUsers.value = await fetchMemberGroupUsers()
	} catch (e) {
		actionError.value = errorMessage(e)
	}
}

// Toggle the "anwesend" checkbox of a board user (either configured
// group): checking adds an attendance row (server timestamps it),
// unchecking removes it.
async function toggleAttendance(user: MemberGroupUser) {
	if (busy.value !== null) {
		return
	}
	const existing = attendanceByUser.value.get(user.userId)
	await runAction('attendance', () => (existing
		? removeParticipant(existing.id)
		: addParticipant(meetingId(), user.userId)))
}

async function runAction(key: string, fn: () => Promise<unknown>) {
	actionError.value = null
	busy.value = key
	try {
		await fn()
		// reload the detail and the shared list so the sidebar groups stay in sync
		await Promise.all([load(true), loadMeetings()])
	} catch (e) {
		actionError.value = errorMessage(e)
		// resync with the server state after a failed action
		await load(true)
	} finally {
		busy.value = null
	}
}

async function submitAgendaItem() {
	const title = newItemTitle.value.trim()
	if (!title || busy.value !== null) {
		return
	}
	await runAction('addItem', async () => {
		await addAgendaItem(meetingId(), title, items.value.length)
		newItemTitle.value = ''
	})
	// keep the focus in the input line for rapid entry
	newItemInput.value?.focus()
}

async function removeItem(item: AgendaItem) {
	await runAction('deleteItem', () => deleteAgendaItem(item.id))
}

async function saveLocation() {
	const loc = locationDraft.value.trim()
	const current = details.value?.meeting.location ?? ''
	if (loc === current || busy.value !== null) {
		return
	}
	await runAction('location', () => setLocation(meetingId(), loc))
}

function cancelLocationEdit() {
	locationDraft.value = details.value?.meeting.location ?? ''
}

// Fill the Beginn picker drafts from the meeting's start date. The start
// date is a user-entered wall time stored naively (the API tags it
// +00:00), so its UTC components are the entered wall time. The pickers
// work in the browser timezone, so the drafts are built from local
// components to display the wall time as-is (same trick as the create
// dialog).
function syncStartDrafts() {
	const raw = details.value?.meeting.startDate
	const parsed = raw ? new Date(raw) : null
	if (!parsed || Number.isNaN(parsed.getTime())) {
		startDateDraft.value = null
		startTimeDraft.value = null
		return
	}
	startDateDraft.value = new Date(parsed.getUTCFullYear(), parsed.getUTCMonth(), parsed.getUTCDate())
	startTimeDraft.value = new Date(1970, 0, 1, parsed.getUTCHours(), parsed.getUTCMinutes())
}

// Save the Beginn when a picker value changes. Reloading afterwards
// refreshes the regenerated title and re-enables "Tagesordnung
// verschicken" when the date moved.
async function saveStartDate() {
	if (busy.value !== null || !startDateDraft.value || !startTimeDraft.value || !details.value) {
		return
	}
	const next = toApiDateTime(startDateDraft.value, startTimeDraft.value)
	// compare wall times: the stored naive time is tagged +00:00, so its
	// UTC components formatted back equal the entered wall time
	const current = details.value.meeting.startDate
	if (current) {
		const c = new Date(current)
		const pad = (n: number) => String(n).padStart(2, '0')
		const currentWall = `${c.getUTCFullYear()}-${pad(c.getUTCMonth() + 1)}-${pad(c.getUTCDate())}`
			+ ` ${pad(c.getUTCHours())}:${pad(c.getUTCMinutes())}:${pad(c.getUTCSeconds())}`
		if (currentWall === next) {
			return
		}
	}
	await runAction('startDate', () => setMeetingStartDate(meetingId(), next))
}

async function onChairChange(event: Event) {
	const userId = (event.target as HTMLSelectElement).value
	if (!userId) {
		return
	}
	await runAction('chair', () => setChair(meetingId(), userId))
}

async function onMinuteTakerChange(event: Event) {
	const userId = (event.target as HTMLSelectElement).value
	if (!userId) {
		return
	}
	await runAction('minuteTaker', () => setMinuteTaker(meetingId(), userId))
}

function armDrag(item: AgendaItem) {
	if (isChairOrMinuteTaker.value && !agendaReadOnly.value && !isApproved.value) {
		dragArmed.value = item.id
	}
}

function resetDrag() {
	dragArmed.value = null
	dragIndex.value = null
	overIndex.value = null
}

function onDragStart(event: DragEvent, index: number) {
	if (dragArmed.value !== items.value[index]?.id) {
		event.preventDefault()
		return
	}
	dragIndex.value = index
	if (event.dataTransfer) {
		event.dataTransfer.effectAllowed = 'move'
		event.dataTransfer.setData('text/plain', String(index))
	}
}

function onDragOver(event: DragEvent, index: number) {
	if (dragIndex.value === null) {
		return
	}
	event.preventDefault()
	if (event.dataTransfer) {
		event.dataTransfer.dropEffect = 'move'
	}
	overIndex.value = index
}

async function onDrop(event: DragEvent, index: number) {
	event.preventDefault()
	const from = dragIndex.value
	resetDrag()
	if (from === null || from === index) {
		return
	}
	const arr = items.value.slice()
	const moved = arr.splice(from, 1)
	arr.splice(index, 0, ...moved)
	items.value = arr
	await runAction('reorder', () => reorderAgendaItems(meetingId(), arr.map((i) => i.id)))
}

async function init() {
	await load()
	await Promise.all([loadChairGroupUsers(), loadMemberGroupUsers()])
	// renew own details locks while editors are open (server TTL: 120s)
	detailsLockHeartbeat = setInterval(renewLocks, 60000)
}

onMounted(init)
onUnmounted(() => {
	if (detailsLockHeartbeat !== null) {
		clearInterval(detailsLockHeartbeat)
		detailsLockHeartbeat = null
	}
	releaseAllLocks()
})
watch(() => route.params.id, async () => {
	releaseAllLocks()
	await load()
})
</script>

<template>
	<div class="meeting-detail">
		<nav class="detail-breadcrumb" aria-label="Brotkrumen">
			<RouterLink :to="groupRoute">
				← {{ groupLabel }}
			</RouterLink>
			<template v-if="details">
				<span class="breadcrumb-sep">/</span>
				<span class="breadcrumb-current">{{ details.meeting.title }}</span>
			</template>
		</nav>

		<NcNoteCard v-if="error" type="error">
			{{ error }}
		</NcNoteCard>

		<div v-if="loading" class="detail-loading">
			<NcLoadingIcon :size="32" />
			Sitzung wird geladen …
		</div>

		<template v-if="details">
			<section v-if="hasActions" class="detail-section">
				<div class="action-row">
					<NcButton
						v-if="isChair && !isApproved && isPlanned && (details.meeting.agendaSentAt === null || details.meeting.agendaChangedSinceSent)"
						variant="primary"
						:disabled="busy !== null"
						@click="runAction('sendAgenda', () => sendAgenda(meetingId()))">
						Tagesordnung verschicken
					</NcButton>
					<NcButton
						v-if="isChair && !isApproved && details.meeting.status === 'planned'"
						variant="primary"
						:disabled="busy !== null"
						@click="runAction('start', () => startMeeting(meetingId()))">
						Sitzung starten
					</NcButton>
					<NcButton
						v-if="isChairOrMinuteTaker && !isApproved && details.meeting.status === 'active'"
						variant="primary"
						:disabled="busy !== null"
						@click="endDialogOpen = true">
						Sitzung beenden
					</NcButton>
					<NcButton
						v-if="isChair && !isApproved && details.meeting.status === 'ended'"
						variant="primary"
						:disabled="busy !== null"
						@click="approve">
						Sitzung genehmigen
					</NcButton>
					<NcButton
						v-if="isApproved && details.meeting.protocolPdfAvailable"
						variant="primary"
						:href="protocolPdfUrl"
						target="_blank">
						PDF öffnen
					</NcButton>
					<NcButton
						v-if="canDeleteMeeting"
						variant="error"
						:disabled="busy !== null"
						@click="deleteDialogOpen = true">
						Sitzung löschen
					</NcButton>
				</div>
			</section>

			<NcNoteCard v-if="actionError" type="error">
				{{ actionError }}
			</NcNoteCard>

			<NcNoteCard v-if="approvedPdfPath" type="success">
				Sitzung genehmigt. Protokoll-PDF gespeichert unter: {{ approvedPdfPath }}
				<a
					v-if="approvedPdfUrl"
					:href="approvedPdfUrl"
					target="_blank"
					rel="noopener noreferrer">
					PDF öffnen
				</a>
			</NcNoteCard>

			<section class="detail-section">
				<h2 class="meeting-title">
					{{ details.meeting.title }}
				</h2>
				<dl class="fields">
					<dt>Beginn</dt>
					<dd>
						<div v-if="canEditStartDate" class="start-date-edit">
							<NcDateTimePicker
								v-model="startDateDraft"
								type="date"
								aria-label="Datum"
								:disabled="busy !== null"
								append-to-body
								placeholder="Datum wählen"
								@update:model-value="saveStartDate" />
							<NcDateTimePicker
								v-model="startTimeDraft"
								type="time"
								aria-label="Uhrzeit"
								:disabled="busy !== null"
								:minute-step="5"
								append-to-body
								placeholder="Uhrzeit wählen"
								@update:model-value="saveStartDate" />
						</div>
						<NcDateTime
							v-else
							:timestamp="new Date(details.meeting.startDate)"
							:relative-time="false"
							:format="dateTimeFormat" />
					</dd>
					<template v-if="details.meeting.status === 'ended' || isApproved">
						<dt>Ende</dt>
						<dd>
							<NcDateTime
								v-if="details.meeting.endedAt"
								:timestamp="new Date(details.meeting.endedAt)"
								:relative-time="false"
								:format="instantFormat" />
							<NcDateTime
								v-else-if="details.meeting.endDate"
								:timestamp="new Date(details.meeting.endDate)"
								:relative-time="false"
								:format="dateTimeFormat" />
							<template v-else>
								–
							</template>
						</dd>
					</template>
					<dt>Ort der Sitzung</dt>
					<dd>
						<input
							v-if="isChair && !isApproved"
							v-model="locationDraft"
							class="location-input"
							type="text"
							maxlength="256"
							placeholder="Ort angeben …"
							:disabled="busy !== null"
							@blur="saveLocation"
							@keydown.enter.prevent="saveLocation"
							@keydown.esc="cancelLocationEdit">
						<template v-else>
							{{ details.meeting.location ?? '–' }}
						</template>
					</dd>
					<dt>Status der Sitzung</dt>
					<dd>{{ statusLabel }}</dd>
					<dt>Erstellt von</dt>
					<dd>
						{{ userDisplay(details.meeting.createdBy) }} am
						<NcDateTime
							:timestamp="new Date(details.meeting.createdAt)"
							:relative-time="false"
							:format="instantFormat" />
					</dd>
				</dl>
			</section>

			<section class="detail-section">
				<h3 class="section-title">
					{{ isPlanned ? 'Tagesordnung' : 'Protokoll' }}
				</h3>

				<template v-if="!isPlanned">
					<div class="detail-sub">
						<dl class="fields">
							<dt>Start der Sitzung am</dt>
							<dd>
								<NcDateTime
									v-if="details.meeting.startedAt"
									:timestamp="new Date(details.meeting.startedAt)"
									:relative-time="false"
									:format="instantFormat" />
								<template v-else>
									–
								</template>
							</dd>
							<dt>Leitung der Sitzung</dt>
							<dd>
								<select
									v-if="isChair && !isApproved"
									class="user-select"
									:value="details.meeting.chair ?? ''"
									:disabled="busy !== null"
									@change="onChairChange">
									<option value="" disabled>
										– nicht gesetzt –
									</option>
									<option
										v-for="u in optionsFor(details.meeting.chair)"
										:key="u.userId"
										:value="u.userId">
										{{ u.displayName }}
									</option>
								</select>
								<template v-else>
									{{ userDisplay(details.meeting.chair) }}
								</template>
							</dd>
							<dt>Schriftführer</dt>
							<dd>
								<select
									v-if="isChair && !isApproved"
									class="user-select"
									:value="details.meeting.minuteTaker ?? ''"
									:disabled="busy !== null"
									@change="onMinuteTakerChange">
									<option value="" disabled>
										– nicht gesetzt –
									</option>
									<option
										v-for="u in optionsFor(details.meeting.minuteTaker)"
										:key="u.userId"
										:value="u.userId">
										{{ u.displayName }}
									</option>
								</select>
								<template v-else>
									{{ userDisplay(details.meeting.minuteTaker) }}
								</template>
							</dd>
						</dl>
					</div>

					<p v-if="rolesMissing" class="roles-hint">
						Bitte zuerst Leitung der Sitzung und Schriftführer auswählen – Feststellung der Anwesenheit und Tagesordnungspunkte werden danach eingeblendet.
					</p>

					<div v-if="!rolesMissing" class="detail-sub">
						<h4 class="detail-sub-title">
							Feststellung der Anwesenheit
						</h4>
						<table class="attendance-table">
							<thead>
								<tr>
									<th>Teilnehmer</th>
									<th>anwesend</th>
								</tr>
							</thead>
							<tbody>
								<tr v-for="row in attendanceRows" :key="row.user.userId">
									<td>{{ row.user.displayName }}</td>
									<td>
										<div class="attendance-cell">
											<input
												type="checkbox"
												class="attendance-checkbox"
												:checked="row.participant !== null"
												:disabled="busy !== null || isApproved || !isChairOrMinuteTaker"
												:aria-label="`Anwesenheit von ${row.user.displayName}`"
												@change="toggleAttendance(row.user)">
											<NcDateTime
												v-if="row.participant"
												:timestamp="new Date(row.participant.participantTimestamp)"
												:relative-time="false"
												:format="instantFormat" />
										</div>
									</td>
								</tr>
							</tbody>
						</table>
					</div>
				</template>

				<h4 v-if="!isPlanned && !rolesMissing" class="detail-sub-title">
					Tagesordnungspunkte
				</h4>

				<ul v-if="isPlanned || !rolesMissing" class="agenda-list">
					<li
						v-for="(item, index) in items"
						:key="item.id"
						class="agenda-row"
						:class="{
							dragging: dragIndex === index,
							'drag-over': overIndex === index && dragIndex !== null && dragIndex !== index,
						}"
						:draggable="isChairOrMinuteTaker && !agendaReadOnly && !isApproved && dragArmed === item.id"
						@dragstart="onDragStart($event, index)"
						@dragover="onDragOver($event, index)"
						@drop="onDrop($event, index)"
						@dragend="resetDrag"
						@mouseup="dragArmed = null">
						<span class="pos">{{ index + 1 }}</span>
						<div class="agenda-title-block">
							<input
								v-if="editingItemId === item.id"
								v-model="editingTitle"
								class="agenda-edit-input"
								type="text"
								maxlength="256"
								aria-label="Tagesordnungspunkt bearbeiten"
								:disabled="busy !== null"
								@keydown.enter.prevent="saveEdit(item)"
								@keydown.esc.prevent="cancelEdit"
								@blur="saveEdit(item)">
							<span v-else class="agenda-title">{{ item.title }}</span>
							<span v-if="!item.fromTypeDefault" class="meta">
								Hinzugefügt von {{ item.createdByDisplayName ?? item.createdBy }} ·
								<NcDateTime
									:timestamp="new Date(item.createdAt)"
									:relative-time="false"
									:format="instantFormat" />
							</span>
						</div>
						<button
							v-if="isChairOrMinuteTaker && !agendaReadOnly && !isApproved"
							type="button"
							class="icon-btn drag-handle"
							:title="`Tagesordnungspunkt ${index + 1} verschieben`"
							@mousedown="armDrag(item)">
							<svg width="10"
								height="16"
								viewBox="0 0 10 16"
								fill="currentColor"
								aria-hidden="true">
								<circle cx="2" cy="2" r="1.5" />
								<circle cx="8" cy="2" r="1.5" />
								<circle cx="2" cy="8" r="1.5" />
								<circle cx="8" cy="8" r="1.5" />
								<circle cx="2" cy="14" r="1.5" />
								<circle cx="8" cy="14" r="1.5" />
							</svg>
						</button>
						<button
							v-if="canEditTitle(item)"
							type="button"
							class="icon-btn edit-btn"
							:title="`Tagesordnungspunkt ${index + 1} bearbeiten`"
							@click="startEdit(item)">
							<svg width="16"
								height="16"
								viewBox="0 0 24 24"
								fill="currentColor"
								aria-hidden="true">
								<path d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04c.39-.39.39-1.02 0-1.41l-2.34-2.34c-.39-.39-1.02-.39-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z" />
							</svg>
						</button>
						<button
							type="button"
							class="icon-btn details-btn"
							:class="{ 'is-open': openDetails[item.id] && !detailsLocked }"
							:title="detailsLocked ? 'Details sind gesperrt, sobald die Sitzung gestartet ist' : `Details zu TOP ${index + 1} ${openDetails[item.id] ? 'ausblenden' : 'einblenden'}`"
							:disabled="detailsLocked"
							:aria-expanded="openDetails[item.id] ?? false"
							@click="toggleDetails(item)">
							<svg width="16"
								height="16"
								viewBox="0 0 24 24"
								fill="currentColor"
								aria-hidden="true">
								<path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3z" />
							</svg>
						</button>
						<button
							v-if="canDelete(item)"
							type="button"
							class="icon-btn delete-btn"
							:title="`Tagesordnungspunkt ${index + 1} löschen`"
							@click="removeItem(item)">
							<svg width="16"
								height="16"
								viewBox="0 0 24 24"
								fill="currentColor"
								aria-hidden="true">
								<path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z" />
							</svg>
						</button>
						<div v-if="openDetails[item.id] && !detailsLocked" class="agenda-item-details">
							<NcNoteCard v-if="detailsLocks[item.id]" type="warning" class="details-lock-notice">
								<div class="details-lock-notice-content">
									<span>
										Diese Details werden gerade von <strong>{{ detailsLocks[item.id].lockedByDisplayName }}</strong>
										bearbeitet. Sie können lesen, aber nicht bearbeiten.
									</span>
									<NcButton
										v-if="canEditDetailsPermission()"
										size="small"
										variant="secondary"
										:title="`${detailsLocks[item.id].lockedByDisplayName} verliert die ungespeicherten Änderungen`"
										@click="forceLock(item)">
										Bearbeitung übernehmen
									</NcButton>
								</div>
							</NcNoteCard>
							<ProtocolEditor
								:model-value="detailsHtml(item)"
								:editable="canEditDetails(item)"
								:upload-image="(file: File) => uploadAgendaItemImage(item.id, file)"
								@update:model-value="onDetailsUpdate(item, $event)"
								@save="onDetailsSave(item)"
								@error="actionError = $event" />
						</div>
					</li>
					<li v-if="!agendaReadOnly && !isApproved" class="new-item-wrapper">
						<div class="agenda-row new-item-row">
							<span class="pos">{{ items.length + 1 }}</span>
							<input
								ref="newItemInput"
								v-model="newItemTitle"
								class="new-item-input"
								type="text"
								placeholder="Neuen Punkt hinzufügen"
								:disabled="busy !== null"
								@keydown.enter.prevent="submitAgendaItem">
						</div>
						<button
							type="button"
							class="icon-btn add-btn"
							title="Punkt hinzufügen"
							:disabled="busy !== null || !newItemTitle.trim()"
							@click="submitAgendaItem">
							<svg width="16"
								height="16"
								viewBox="0 0 24 24"
								fill="currentColor"
								aria-hidden="true">
								<path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z" />
							</svg>
						</button>
					</li>
				</ul>

				<template v-if="!isPlanned && !rolesMissing && (agendaReadOnly || (isChairOrMinuteTaker && !isApproved))">
					<div class="detail-sub finalize-block">
						<p v-if="agendaReadOnly" class="readonly-note">
							Die Tagesordnung ist genehmigt.
						</p>
						<NcButton
							v-else-if="isChairOrMinuteTaker && !isApproved"
							variant="primary"
							:disabled="busy !== null"
							@click="finalizeAgendaWithFlush">
							Tagesordnung genehmigen
						</NcButton>
					</div>
				</template>

				<template v-if="(agendaReadOnly || isApproved) && !rolesMissing">
					<div v-for="item in items" :key="item.id" class="protocol-item">
						<h4 class="detail-sub-title protocol-item-title">
							TOP {{ item.position + 1 }}: {{ item.title }}
						</h4>
						<ProtocolEditor
							:model-value="protocolDrafts[item.id] ?? ''"
							:editable="canEditProtocol(item)"
							:upload-image="async (file: File) => uploadProtocolEntryImage(await ensureProtocolEntry(item), file)"
							@update:model-value="onProtocolUpdate(item, $event)"
							@save="onProtocolSave(item)"
							@error="actionError = $event" />
						<div class="resolution-block">
							<label class="resolution-toggle">
								<input
									type="checkbox"
									class="resolution-checkbox"
									:checked="resolutionChecked[item.id] ?? false"
									:disabled="isApproved || !isChairOrMinuteTaker"
									@change="onResolutionToggle(item, $event)">
								Beschluss fassen
							</label>
							<div v-if="resolutionChecked[item.id]" class="resolution-section">
								<h4 class="detail-sub-title resolution-section-title">
									Beschlussfassung
								</h4>
								<input
									v-model="resolutionDraft(item).title"
									class="resolution-input"
									type="text"
									maxlength="256"
									placeholder="Titel des Beschlusses"
									aria-label="Beschlusstitel"
									:disabled="isApproved || !isChairOrMinuteTaker"
									@input="onResolutionInput(item)"
									@blur="onResolutionBlur(item)">
								<textarea
									v-model="resolutionDraft(item).description"
									class="resolution-textarea"
									rows="3"
									placeholder="Beschreibung des Beschlusses"
									aria-label="Beschlussbeschreibung"
									:disabled="isApproved || !isChairOrMinuteTaker"
									@input="onResolutionInput(item)"
									@blur="onResolutionBlur(item)" />
								<select
									v-model="resolutionDraft(item).result"
									class="resolution-select"
									aria-label="Beschlussergebnis"
									:disabled="isApproved || !isChairOrMinuteTaker"
									@change="onResolutionResultChange(item)">
									<option value="" disabled>
										– Ergebnis wählen –
									</option>
									<option value="unanimous">
										Einstimmig angenommen
									</option>
									<option value="adopted">
										Angenommen
									</option>
									<option value="rejected">
										Abgelehnt
									</option>
								</select>
								<p v-if="!resolutionComplete(item)" class="resolution-hint">
									Alle Felder sind Pflichtfelder. Der Beschluss wird gespeichert, sobald alle ausgefüllt sind.
								</p>
							</div>
						</div>
					</div>
				</template>

				<div
					v-if="isChairOrMinuteTaker && !isApproved && details.meeting.status === 'active' && !rolesMissing"
					class="end-meeting-bottom">
					<NcButton
						variant="primary"
						:disabled="busy !== null"
						@click="endDialogOpen = true">
						Sitzung beenden
					</NcButton>
				</div>
			</section>
		</template>

		<NcDialog
			:open="deleteDialogOpen"
			name="Sitzung löschen"
			:close-on-click-outside="true"
			@update:open="deleteDialogOpen = $event">
			<div class="delete-dialog">
				<p>
					Möchten Sie die Sitzung „{{ details?.meeting.title }}“ wirklich löschen?
					Alle zugehörigen Daten (Tagesordnung, Protokoll, Teilnehmer, Beschlüsse und Todos)
					werden unwiderruflich gelöscht.
				</p>
				<div class="delete-dialog-actions">
					<NcButton variant="secondary" @click="deleteDialogOpen = false">
						Abbrechen
					</NcButton>
					<NcButton variant="error" :disabled="busy !== null" @click="confirmDeleteMeeting">
						Endgültig löschen
					</NcButton>
				</div>
			</div>
		</NcDialog>

		<NcDialog
			:open="endDialogOpen"
			name="Sitzung beenden"
			:close-on-click-outside="true"
			@update:open="endDialogOpen = $event">
			<div class="delete-dialog">
				<p>
					Möchten Sie die Sitzung „{{ details?.meeting.title }}“ wirklich beenden?
				</p>
				<div class="delete-dialog-actions">
					<NcButton variant="secondary" @click="endDialogOpen = false">
						Abbrechen
					</NcButton>
					<NcButton variant="primary" :disabled="busy !== null" @click="confirmEndMeeting">
						Sitzung beenden
					</NcButton>
				</div>
			</div>
		</NcDialog>

		<NcDialog
			:open="resolutionDeleteDialogOpen"
			name="Beschluss löschen"
			:close-on-click-outside="true"
			@update:open="resolutionDeleteDialogOpen = $event">
			<div class="delete-dialog">
				<p>
					Möchten Sie den Beschluss zu „{{ pendingResolutionDelete?.title }}“ wirklich löschen?
				</p>
				<div class="delete-dialog-actions">
					<NcButton variant="secondary" @click="cancelResolutionDelete">
						Abbrechen
					</NcButton>
					<NcButton variant="error" :disabled="busy !== null" @click="confirmResolutionDelete">
						Endgültig löschen
					</NcButton>
				</div>
			</div>
		</NcDialog>
	</div>
</template>

<style scoped>
.meeting-detail {
	/* top padding clears the sidebar toggle button floating over the content */
	padding: 52px 20px 24px;
	max-width: 900px;
	/* uniform content font size; only the meeting title and the section
	   name are larger (see .meeting-title / .section-title) */
	font-size: 14px;
}

.detail-breadcrumb {
	display: flex;
	align-items: center;
	gap: 8px;
	margin-bottom: 16px;
	font-size: 14px;
}

.detail-breadcrumb a {
	color: var(--color-primary);
	text-decoration: none;
}

.detail-breadcrumb a:hover {
	text-decoration: underline;
}

.breadcrumb-sep,
.breadcrumb-current {
	color: var(--color-text-maxcontrast);
}

.detail-loading {
	display: flex;
	align-items: center;
	gap: 8px;
	margin: 16px 0;
}

.detail-section {
	padding: 20px 0;
	border-bottom: 1px solid var(--color-border);
}

.detail-section:last-of-type {
	border-bottom: none;
}

.meeting-title {
	margin: 0 0 16px;
	font-size: 20px;
}

.section-title {
	margin: 0 0 12px;
	font-size: 16px;
}

.action-row {
	display: flex;
	gap: 12px;
	flex-wrap: wrap;
}

.delete-dialog {
	padding: 4px;
	min-width: 320px;
	max-width: 480px;
}

.delete-dialog p {
	margin: 0 0 16px;
	line-height: 1.5;
}

.delete-dialog-actions {
	display: flex;
	justify-content: flex-end;
	gap: 8px;
}

.fields {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 10px 20px;
	margin: 0;
	align-items: center;
}

.fields dt {
	font-weight: bold;
	/* reset Nextcloud core server.css global dt/dd styles (settings pages) */
	display: block;
	width: auto;
	white-space: normal;
	text-align: start;
	padding: 0;
}

.fields dd {
	margin: 0;
	min-width: 0;
	display: block;
	padding: 0;
}

.location-input,
.user-select {
	padding: 6px 10px;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large);
	background: var(--color-main-background);
	color: var(--color-main-text);
	font-size: 14px;
	/* reset Nextcloud core server.css global input/select widths */
	width: auto;
	min-height: 0;
}

.location-input {
	cursor: text;
}

.location-input {
	width: 280px;
	max-width: 100%;
}

/* Beginn date/time pickers in the header (planned meetings) */
.start-date-edit {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}

.start-date-edit :deep(.dp__main) {
	width: auto;
}

.start-date-edit :deep(.dp__input_wrap) {
	width: 160px;
	max-width: 100%;
}

.user-select {
	min-width: 220px;
}

.agenda-list {
	list-style: none;
	margin: 0;
	padding: 0;
}

.agenda-row {
	display: flex;
	align-items: center;
	gap: 10px;
	padding: 8px 14px;
	min-height: 40px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	margin-bottom: 6px;
	background: var(--color-main-background);
	/* the details editor wraps onto its own line below the row */
	flex-wrap: wrap;
}

.agenda-row.dragging {
	opacity: 0.5;
}

.agenda-row.drag-over {
	outline: 2px dashed var(--color-primary);
	outline-offset: -2px;
}

.pos {
	flex-shrink: 0;
	min-width: 22px;
	text-align: right;
	color: var(--color-text-maxcontrast);
}

.agenda-title-block {
	flex: 1 1 auto;
	min-width: 0;
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.agenda-title {
	min-width: 0;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
	font-size: 14px;
	font-weight: bold;
}

.agenda-edit-input {
	flex: 0 1 auto;
	min-width: 120px;
	font-size: 14px;
	color: var(--color-main-text);
	background: transparent;
	border: none;
	border-bottom: 1px solid var(--color-primary);
	padding: 2px 0;
	outline: none;
	/* reset Nextcloud core server.css global input width/min-height */
	width: auto;
	min-height: 0;
}

.meta {
	white-space: nowrap;
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}

.icon-btn {
	display: flex;
	align-items: center;
	background: none;
	border: none;
	padding: 6px;
	border-radius: var(--border-radius-large);
	color: var(--color-text-maxcontrast);
	cursor: pointer;
	/* reset Nextcloud core server.css global button width/min-height */
	width: auto;
	min-height: 0;
}

.icon-btn:hover {
	background: var(--color-background-hover);
	color: var(--color-main-text);
}

.drag-handle {
	cursor: grab;
}

.drag-handle:active {
	cursor: grabbing;
}

.delete-btn:hover {
	color: var(--sitzungen-error);
}

.edit-btn:hover {
	color: var(--color-primary);
}

.agenda-item-details {
	flex-basis: 100%;
	margin: 6px 0 2px 32px;
}

.details-lock-notice {
	margin-bottom: 8px;
}

.details-lock-notice-content {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	flex-wrap: wrap;
}

.details-btn.is-open {
	color: var(--color-primary);
}

.details-btn:disabled {
	opacity: 0.4;
	cursor: default;
}

.new-item-wrapper {
	display: flex;
	align-items: center;
	gap: 8px;
}

.new-item-row {
	flex: 1;
	min-width: 0;
}

.new-item-row:focus-within {
	border-color: var(--color-primary);
}

.new-item-input {
	flex: 1;
	min-width: 0;
	min-height: 0;
	width: auto;
	border: none;
	background: transparent;
	padding: 4px 0;
	font-size: 14px;
	color: var(--color-main-text);
	outline: none;
}

.add-btn {
	flex-shrink: 0;
	width: 28px;
	height: 28px;
	justify-content: center;
}

.add-btn:hover:not(:disabled) {
	color: var(--color-primary);
}

.add-btn:disabled {
	opacity: 0.4;
	cursor: default;
}

/* "detail-sub" instead of "sub-section": Nextcloud core server.css defines
   a global .sub-section class with margin-inline-start: 27px, which would
   indent all sub-section content */
.detail-sub {
	margin-bottom: 24px;
}

.detail-sub:last-child {
	margin-bottom: 0;
}

.detail-sub-title {
	margin: 0 0 10px;
	font-size: 14px;
	font-weight: bold;
}

.finalize-block {
	margin-top: 16px;
}

.end-meeting-bottom {
	display: flex;
	justify-content: flex-end;
	margin-top: 24px;
	padding-top: 16px;
	border-top: 1px solid var(--color-border);
}

.attendance-table {
	border-collapse: collapse;
	width: 100%;
	max-width: 560px;
}

.attendance-table th,
.attendance-table td {
	text-align: left;
	padding: 8px 12px;
	border-bottom: 1px solid var(--color-border);
}

.attendance-table th {
	color: var(--color-text-maxcontrast);
}

.attendance-cell {
	display: flex;
	align-items: center;
	gap: 10px;
}

.attendance-checkbox {
	/* reset Nextcloud core server.css global input width/min-height */
	width: auto;
	min-height: 0;
	margin: 0;
	cursor: pointer;
}

.readonly-note {
	color: var(--color-text-maxcontrast);
	margin: 0;
}

.roles-hint {
	color: var(--color-text-maxcontrast);
	margin: 0 0 12px;
}

.protocol-item {
	margin-bottom: 20px;
}

.protocol-item-title {
	margin-bottom: 6px;
}

.resolution-block {
	margin-top: 12px;
}

.resolution-toggle {
	display: flex;
	align-items: center;
	gap: 8px;
	font-weight: 600;
	cursor: pointer;
	width: fit-content;
}

.resolution-checkbox {
	/* reset Nextcloud core server.css global input width/min-height */
	width: auto;
	min-height: 0;
	margin: 0;
	cursor: pointer;
}

.resolution-section {
	margin-top: 8px;
	padding: 12px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.resolution-section-title {
	margin: 0;
}

.resolution-input,
.resolution-textarea,
.resolution-select {
	padding: 6px 10px;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large);
	background: var(--color-main-background);
	color: var(--color-main-text);
	font-size: 14px;
	font-family: inherit;
	/* reset Nextcloud core server.css global input/select widths */
	width: 100%;
	min-height: 0;
	margin: 0;
}

.resolution-input {
	cursor: text;
}

.resolution-textarea {
	resize: vertical;
}

.resolution-hint {
	margin: 0;
	font-size: 13px;
	color: var(--color-text-maxcontrast);
}
</style>
