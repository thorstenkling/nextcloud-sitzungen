import { ref } from 'vue'
import { errorMessage, fetchMeetings } from './api'
import type { Meeting } from './api'

export type MeetingFilter = 'planned' | 'ended' | 'approved'

// Shared meetings state: the sidebar (App.vue) and the list view both read
// from here, so navigation groups and content list never diverge.
export const meetings = ref<Meeting[]>([])
export const meetingsLoading = ref(false)
export const meetingsError = ref<string | null>(null)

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
// the ended state, and ended wins over planned/active.
export function filterMeetings(list: Meeting[], filter: MeetingFilter): Meeting[] {
	if (filter === 'approved') {
		return list.filter((m) => m.protocolStatus === 'approved')
	}
	if (filter === 'ended') {
		return list.filter((m) => m.status === 'ended' && m.protocolStatus !== 'approved')
	}
	return list.filter(
		(m) => (m.status === 'planned' || m.status === 'active') && m.protocolStatus !== 'approved',
	)
}
