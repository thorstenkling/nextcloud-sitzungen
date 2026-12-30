import { ref } from 'vue'
import { errorMessage, fetchCurrentUser, fetchMeetings } from './api'
import type { CurrentUser, Meeting } from './api'

export type MeetingFilter = 'planned' | 'active' | 'ended' | 'approved'

// Shared meetings state: the sidebar (App.vue) and the list view both read
// from here, so navigation groups and content list never diverge.
export const meetings = ref<Meeting[]>([])
export const meetingsLoading = ref(false)
export const meetingsError = ref<string | null>(null)

// Roles of the current user; the sidebar uses them to show the
// "Einstellungen" entry only to chair group members and admins.
export const currentUser = ref<CurrentUser | null>(null)

export async function loadCurrentUser(): Promise<void> {
	try {
		currentUser.value = await fetchCurrentUser()
	} catch {
		currentUser.value = null
	}
}

/** May the current user maintain the meeting type configuration? */
export function canManageTypes(): boolean {
	const u = currentUser.value
	return u !== null && (u.isChair || u.isAdmin)
}

export async function loadMeetings(): Promise<void> {
	meetingsLoading.value = true
	meetingsError.value = null
	try {
		meetings.value = await fetchMeetings()
	} catch (e) {
		meetingsError.value = errorMessage(e)
	} finally {
		meetingsLoading.value = false
	}
}

// Assign each meeting to exactly one group: an approved protocol wins over
// the workflow status, then ended, then active, then planned.
export function meetingGroup(m: Meeting): MeetingFilter {
	if (m.protocolStatus === 'approved') {
		return 'approved'
	}
	if (m.status === 'ended') {
		return 'ended'
	}
	if (m.status === 'active') {
		return 'active'
	}
	return 'planned'
}

export function filterMeetings(list: Meeting[], filter: MeetingFilter): Meeting[] {
	return list.filter((m) => meetingGroup(m) === filter)
}
