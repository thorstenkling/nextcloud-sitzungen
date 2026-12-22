import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

const apiUrl = (path: string) => generateUrl('/apps/sitzungen/api/v1' + path)

export interface Meeting {
	id: number
	title: string
	startDate: string
	endDate: string | null
	status: 'planned' | 'active' | 'ended'
	agendaFinalized: boolean
	agendaApproved: boolean
	protocolStatus: 'draft' | 'pending_approval' | 'approved'
	minuteTaker: string | null
	location: string | null
	chair: string | null
	startedAt: string | null
	endedAt: string | null
	createdBy: string
	createdAt: string
	updatedAt: string
}

export interface ProtocolEntry {
	id: number
	agendaItemId: number
	author: string
	content: string
	createdAt: string
	updatedAt: string
}

export interface AgendaItem {
	id: number
	meetingId: number
	title: string
	position: number
	createdBy: string
	createdByDisplayName?: string
	createdAt: string
	updatedAt: string
	protocolEntries?: ProtocolEntry[]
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

export interface MeetingDetails {
	meeting: Meeting
	items: AgendaItem[]
	participants: Participant[]
	permissions: {
		userId: string
		isChair: boolean
		isBoardMember: boolean
	}
}

/**
 * Extract a user-readable message from an API error response.
 *
 * @param e the caught error
 */
export function errorMessage(e: unknown): string {
	if (axios.isAxiosError(e)) {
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

export async function createMeeting(title: string, startDate: string): Promise<Meeting> {
	const { data } = await axios.post(apiUrl('/meetings'), { title, startDate })
	return data
}

export async function fetchMeeting(id: number): Promise<MeetingDetails> {
	const { data } = await axios.get(apiUrl(`/meetings/${id}`))
	return data
}

export async function addAgendaItem(meetingId: number, title: string, position?: number): Promise<AgendaItem> {
	const { data } = await axios.post(apiUrl(`/meetings/${meetingId}/agenda-items`), { title, position })
	return data
}

export async function deleteAgendaItem(id: number): Promise<void> {
	await axios.delete(apiUrl(`/agenda-items/${id}`))
}

export async function reorderAgendaItems(meetingId: number, ids: number[]): Promise<AgendaItem[]> {
	const { data } = await axios.put(apiUrl(`/meetings/${meetingId}/agenda-items/order`), { ids })
	return data
}

export async function finalizeAgenda(id: number): Promise<Meeting> {
	const { data } = await axios.post(apiUrl(`/meetings/${id}/finalize`))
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

export async function setMinuteTaker(id: number, userId: string): Promise<Meeting> {
	const { data } = await axios.put(apiUrl(`/meetings/${id}/minute-taker`), { userId })
	return data
}

export async function setLocation(id: number, location: string): Promise<Meeting> {
	const { data } = await axios.put(apiUrl(`/meetings/${id}/location`), { location })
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

/**
 * Convert a Date from NcDateTimePicker to the API datetime format.
 *
 * The picker binds the selected wall-clock time as the Date's UTC components
 * (its value is "tied to UTC"; timezone conversion is up to the app), and the
 * backend stores naive wall time, so the UTC components are sent as-is.
 *
 * @param date the picked date
 */
export function toApiDateTime(date: Date): string {
	const pad = (n: number) => String(n).padStart(2, '0')
	return `${date.getUTCFullYear()}-${pad(date.getUTCMonth() + 1)}-${pad(date.getUTCDate())}`
		+ ` ${pad(date.getUTCHours())}:${pad(date.getUTCMinutes())}:${pad(date.getUTCSeconds())}`
}
