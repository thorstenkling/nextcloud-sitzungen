import axios, { isAxiosError } from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

const apiUrl = (path: string) => generateUrl('/apps/sitzungen/api/v1' + path)

export interface Meeting {
	id: number
	title: string
	startDate: string
	endDate: string | null
	status: 'planned' | 'active' | 'ended'
	agendaFinalized: boolean
	agendaSentAt: string | null
	/** true when the TOP list changed after the agenda was sent */
	agendaChangedSinceSent: boolean
	agendaApproved: boolean
	protocolStatus: 'draft' | 'pending_approval' | 'approved'
	minuteTaker: string | null
	location: string | null
	chair: string | null
	typeId: number | null
	startedAt: string | null
	endedAt: string | null
	createdBy: string
	createdAt: string
	updatedAt: string
	/** true when a protocol PDF was stored for this (approved) meeting */
	protocolPdfAvailable: boolean
}

export interface ProtocolEntry {
	id: number
	agendaItemId: number
	author: string
	content: string
	createdAt: string
	updatedAt: string
}

export type ResolutionResult = 'unanimous' | 'adopted' | 'rejected'

export interface Resolution {
	id: number
	meetingId: number
	agendaItemId: number
	title: string
	description: string | null
	createdBy: string
	result: ResolutionResult | null
	createdAt: string
	updatedAt: string
}

/** Resolution as returned by the list/search endpoints (with meeting and TOP info) */
export interface ResolutionListItem extends Resolution {
	meetingDate: string | null
	meetingTitle: string
	/** null when the agenda item was deleted (no cascade to resolutions) */
	agendaItemTitle: string | null
	agendaItemPosition: number | null
}

export interface DetailsLock {
	lockedBy: string
	lockedByDisplayName: string
	lockedAt: string
	expiresAt: string
}

export interface AgendaItem {
	id: number
	meetingId: number
	title: string
	/** sanitized HTML rich text details of the line item */
	details: string | null
	position: number
	createdBy: string
	createdByDisplayName?: string
	fromTypeDefault: boolean
	createdAt: string
	updatedAt: string
	protocolEntries?: ProtocolEntry[]
	resolution?: Resolution | null
	/** active details edit lock of another user, null when free */
	detailsLock?: DetailsLock | null
}

export interface Participant {
	id: number
	meetingId: number
	userId: string
	participantTimestamp: string
}

export interface ChairGroupUser {
	userId: string
	displayName: string
}

export type MemberGroupUser = ChairGroupUser

export interface TypeItem {
	id: number
	typeId: number
	title: string
	/** sanitized HTML rich text default details of the line item */
	details: string | null
	position: number
}

export interface MeetingType {
	id: number
	name: string
	defaultLocation: string | null
	defaultTime: string | null
	position: number
	items: TypeItem[]
}

export interface SettingsGroup {
	id: string
	displayName: string
}

export interface Settings {
	chairGroup: string
	memberGroup: string
	pdfFolder: string
	agendaMailSubject: string
	agendaMailBody: string
	groups: SettingsGroup[]
	types: MeetingType[]
}

export interface MeetingDetails {
	meeting: Meeting
	items: AgendaItem[]
	participants: Participant[]
	permissions: {
		userId: string
		isChair: boolean
		isBoardMember: boolean
		/** Nextcloud timezone of the viewing user, for rendering UTC instants */
		timezone: string
	}
}

/**
 * Extract a user-readable message from an API error response.
 *
 * @param e the caught error
 */
export function errorMessage(e: unknown): string {
	if (isAxiosError(e)) {
		const data = e.response?.data as { message?: string } | undefined
		if (data?.message) {
			return data.message
		}
		if (e.response) {
			return `HTTP ${e.response.status}`
		}
		return e.message
	}
	return e instanceof Error ? e.message : String(e)
}

export async function fetchMeetings(): Promise<Meeting[]> {
	const { data } = await axios.get(apiUrl('/meetings'))
	return data
}

export async function createMeeting(startDate: string, typeId: number): Promise<Meeting> {
	const { data } = await axios.post(apiUrl('/meetings'), { startDate, typeId })
	return data
}

export async function fetchMeeting(id: number): Promise<MeetingDetails> {
	const { data } = await axios.get(apiUrl(`/meetings/${id}`))
	return data
}

export async function deleteMeeting(id: number): Promise<void> {
	await axios.delete(apiUrl(`/meetings/${id}`))
}

export async function addAgendaItem(meetingId: number, title: string, position?: number): Promise<AgendaItem> {
	const { data } = await axios.post(apiUrl(`/meetings/${meetingId}/agenda-items`), { title, position })
	return data
}

export async function deleteAgendaItem(id: number): Promise<void> {
	await axios.delete(apiUrl(`/agenda-items/${id}`))
}

export async function updateAgendaItem(id: number, title: string): Promise<AgendaItem> {
	const { data } = await axios.put(apiUrl(`/agenda-items/${id}`), { title })
	return data
}

export async function updateAgendaItemDetails(id: number, details: string): Promise<AgendaItem> {
	const { data } = await axios.put(apiUrl(`/agenda-items/${id}`), { details })
	return data
}

export async function acquireDetailsLock(id: number): Promise<DetailsLock> {
	const { data } = await axios.post(apiUrl(`/agenda-items/${id}/details-lock`))
	return data
}

export async function forceDetailsLock(id: number): Promise<DetailsLock> {
	const { data } = await axios.post(apiUrl(`/agenda-items/${id}/details-lock/force`))
	return data
}

export async function releaseDetailsLock(id: number): Promise<void> {
	await axios.delete(apiUrl(`/agenda-items/${id}/details-lock`))
}

/**
 * Extracts the lock info from a 409 conflict error response, if present.
 * @param e
 */
export function lockFromError(e: unknown): DetailsLock | null {
	if (isAxiosError(e) && e.response?.status === 409) {
		const lock = (e.response.data as { lock?: DetailsLock | null } | undefined)?.lock
		if (lock !== undefined && lock !== null) {
			return lock
		}
	}
	return null
}

export async function reorderAgendaItems(meetingId: number, ids: number[]): Promise<AgendaItem[]> {
	const { data } = await axios.put(apiUrl(`/meetings/${meetingId}/agenda-items/order`), { ids })
	return data
}

export async function finalizeAgenda(id: number): Promise<Meeting> {
	const { data } = await axios.post(apiUrl(`/meetings/${id}/finalize`))
	return data
}

export async function sendAgenda(id: number): Promise<Meeting> {
	const { data } = await axios.post(apiUrl(`/meetings/${id}/send-agenda`))
	return data
}

export async function startMeeting(id: number): Promise<Meeting> {
	const { data } = await axios.post(apiUrl(`/meetings/${id}/start`))
	return data
}

export async function endMeeting(id: number): Promise<Meeting> {
	const { data } = await axios.post(apiUrl(`/meetings/${id}/end`))
	return data
}

export async function approveMeeting(id: number): Promise<{ meeting: Meeting; pdfPath: string; pdfFileId: number }> {
	const { data } = await axios.post(apiUrl(`/meetings/${id}/approve`))
	return data
}

export async function setMinuteTaker(id: number, userId: string): Promise<Meeting> {
	const { data } = await axios.put(apiUrl(`/meetings/${id}/minute-taker`), { userId })
	return data
}

export async function setLocation(id: number, location: string): Promise<Meeting> {
	const { data } = await axios.put(apiUrl(`/meetings/${id}/location`), { location })
	return data
}

export async function setMeetingStartDate(id: number, startDate: string): Promise<Meeting> {
	const { data } = await axios.put(apiUrl(`/meetings/${id}/start-date`), { startDate })
	return data
}

export async function setChair(id: number, userId: string): Promise<Meeting> {
	const { data } = await axios.put(apiUrl(`/meetings/${id}/chair`), { userId })
	return data
}

export async function fetchChairGroupUsers(): Promise<ChairGroupUser[]> {
	const { data } = await axios.get(apiUrl('/users/chair-group'))
	return data
}

export interface CurrentUser {
	userId: string | null
	displayName: string | null
	isChair: boolean
	isBoardMember: boolean
	isAdmin: boolean
}

export async function fetchCurrentUser(): Promise<CurrentUser> {
	const { data } = await axios.get(apiUrl('/users/me'))
	return data
}

export async function fetchMemberGroupUsers(): Promise<MemberGroupUser[]> {
	const { data } = await axios.get(apiUrl('/users/member-group'))
	return data
}

export async function addParticipant(meetingId: number, userId: string): Promise<Participant> {
	const { data } = await axios.post(apiUrl(`/meetings/${meetingId}/participants`), { userId })
	return data
}

export async function removeParticipant(id: number): Promise<void> {
	await axios.delete(apiUrl(`/participants/${id}`))
}

export async function createProtocolEntry(agendaItemId: number, content: string): Promise<ProtocolEntry> {
	const { data } = await axios.post(apiUrl(`/agenda-items/${agendaItemId}/protocol-entries`), { content })
	return data
}

export async function updateProtocolEntry(id: number, content: string): Promise<ProtocolEntry> {
	const { data } = await axios.put(apiUrl(`/protocol-entries/${id}`), { content })
	return data
}

export async function deleteProtocolEntry(id: number): Promise<void> {
	await axios.delete(apiUrl(`/protocol-entries/${id}`))
}

export async function createResolution(agendaItemId: number, title: string, description: string, result: ResolutionResult): Promise<Resolution> {
	const { data } = await axios.post(apiUrl(`/agenda-items/${agendaItemId}/resolutions`), { title, description, result })
	return data
}

export async function updateResolution(id: number, title: string, description: string, result: ResolutionResult): Promise<Resolution> {
	const { data } = await axios.put(apiUrl(`/resolutions/${id}`), { title, description, result })
	return data
}

export async function deleteResolution(id: number): Promise<void> {
	await axios.delete(apiUrl(`/resolutions/${id}`))
}

export async function fetchResolutions(): Promise<ResolutionListItem[]> {
	const { data } = await axios.get(apiUrl('/resolutions'))
	return data
}

export async function searchResolutions(query: string): Promise<ResolutionListItem[]> {
	const { data } = await axios.get(apiUrl('/resolutions/search'), { params: { query } })
	return data
}

export interface UploadedImage {
	id: number
	url: string
}

/**
 * Upload an image attached to a protocol entry (multipart field "image").
 * Returns the image id and the absolute URL of the image serving endpoint.
 *
 * @param entryId protocol entry id the image is attached to
 * @param file the image file from the file picker
 */
export async function uploadProtocolEntryImage(entryId: number, file: File): Promise<UploadedImage> {
	const form = new FormData()
	form.append('image', file)
	const { data } = await axios.post(apiUrl(`/protocol-entries/${entryId}/images`), form)
	return data
}

/**
 * Upload an image attached to an agenda item's details (multipart field
 * "image"). Returns the image id and the absolute URL of the image
 * serving endpoint.
 *
 * @param itemId agenda item id the image is attached to
 * @param file the image file from the file picker, drop or paste
 */
export async function uploadAgendaItemImage(itemId: number, file: File): Promise<UploadedImage> {
	const form = new FormData()
	form.append('image', file)
	const { data } = await axios.post(apiUrl(`/agenda-items/${itemId}/images`), form)
	return data
}

/**
 * Combine the date picker and time picker values into the API datetime format.
 *
 * NcDateTimePicker binds the selected wall-clock time as the Date's LOCAL
 * components (the picker works in the browser timezone), and the backend
 * stores naive wall time, so the local components are sent as-is.
 *
 * @param date the picked date
 * @param time the picked time
 */
export function toApiDateTime(date: Date, time: Date): string {
	const pad = (n: number) => String(n).padStart(2, '0')
	return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
		+ ` ${pad(time.getHours())}:${pad(time.getMinutes())}:${pad(time.getSeconds())}`
}

export async function fetchSettings(): Promise<Settings> {
	const { data } = await axios.get(apiUrl('/settings'))
	return data
}

export async function saveSettings(chairGroup: string, memberGroup: string, pdfFolder: string): Promise<Settings> {
	const { data } = await axios.put(apiUrl('/settings'), { chairGroup, memberGroup, pdfFolder })
	return data
}

export async function saveAgendaMail(subject: string, body: string): Promise<Settings> {
	const { data } = await axios.put(apiUrl('/settings/agenda-mail'), { subject, body })
	return data
}

export async function fetchMeetingTypes(): Promise<MeetingType[]> {
	const { data } = await axios.get(apiUrl('/meeting-types'))
	return data
}

export async function createType(name: string, defaultLocation: string | null, defaultTime: string | null = null): Promise<MeetingType> {
	const { data } = await axios.post(apiUrl('/settings/types'), { name, defaultLocation, defaultTime })
	return data
}

export async function updateType(id: number, name: string, defaultLocation: string | null, defaultTime: string | null): Promise<MeetingType> {
	const { data } = await axios.put(apiUrl(`/settings/types/${id}`), { name, defaultLocation, defaultTime })
	return data
}

export async function deleteType(id: number): Promise<void> {
	await axios.delete(apiUrl(`/settings/types/${id}`))
}

export async function reorderTypes(ids: number[]): Promise<MeetingType[]> {
	const { data } = await axios.put(apiUrl('/settings/types/order'), { ids })
	return data
}

export async function createTypeItem(typeId: number, title: string): Promise<TypeItem> {
	const { data } = await axios.post(apiUrl(`/settings/types/${typeId}/items`), { title })
	return data
}

export async function deleteTypeItem(id: number): Promise<void> {
	await axios.delete(apiUrl(`/settings/items/${id}`))
}

export async function updateTypeItem(id: number, title: string): Promise<TypeItem> {
	const { data } = await axios.put(apiUrl(`/settings/items/${id}`), { title })
	return data
}

export async function updateTypeItemDetails(id: number, details: string): Promise<TypeItem> {
	const { data } = await axios.put(apiUrl(`/settings/items/${id}`), { details })
	return data
}

export async function reorderTypeItems(typeId: number, ids: number[]): Promise<TypeItem[]> {
	const { data } = await axios.put(apiUrl(`/settings/types/${typeId}/items/order`), { ids })
	return data
}

// --- Admin: data export / import / delete ---

export interface ImportUserRef {
	id: string
	displayName: string
	existsOnTarget: boolean
	matchedTargetId: string | null
}

export interface ImportGroupRef {
	id: string
	displayName: string
	matchedTargetId: string | null
}

export interface ImportReport {
	formatVersion: number
	appVersion: string
	exportedAt: string | null
	instanceUrl: string | null
	counts: Record<string, number>
	users: ImportUserRef[]
	targetUsers: { id: string, displayName: string }[]
	groups: Record<string, ImportGroupRef>
	targetGroups: { id: string, displayName: string }[]
	pdfFolder: string
	pdfsIncluded: number
	warnings: string[]
}

export interface ImportMappings {
	users: Record<string, string>
	groups: { chairGroup: string | null, memberGroup: string | null }
	pdfFolder: string
}

export interface ImportResult {
	counts: Record<string, number>
	warnings: string[]
	settings: { chairGroup: string | null, memberGroup: string | null, pdfFolder: string }
}

export function adminExportUrl(): string {
	return generateUrl('/apps/sitzungen/api/v1/admin/export')
}

export async function validateImport(file: File): Promise<ImportReport> {
	const form = new FormData()
	form.append('file', file)
	const { data } = await axios.post(apiUrl('/admin/import/validate'), form)
	return data
}

export async function executeImport(file: File, mappings: ImportMappings): Promise<ImportResult> {
	const form = new FormData()
	form.append('file', file)
	form.append('mappings', JSON.stringify(mappings))
	const { data } = await axios.post(apiUrl('/admin/import'), form)
	return data
}

export async function deleteAllData(): Promise<Record<string, number>> {
	const { data } = await axios.post(apiUrl('/admin/delete-all'))
	return data.deleted
}
