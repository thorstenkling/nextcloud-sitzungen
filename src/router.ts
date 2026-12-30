import { createRouter, createWebHashHistory } from 'vue-router'
import MeetingDetailView from './views/MeetingDetailView.vue'
import MeetingsView from './views/MeetingsView.vue'
import ResolutionsView from './views/ResolutionsView.vue'
import SettingsView from './views/SettingsView.vue'

// Hash history: the PageController only serves the app root '/', so deep
// links work without a server-side catch-all route.
export const router = createRouter({
	history: createWebHashHistory(),
	routes: [
		{ path: '/', redirect: { name: 'planned' } },
		{ path: '/planned', name: 'planned', component: MeetingsView, meta: { filter: 'planned' } },
		{ path: '/active', name: 'active', component: MeetingsView, meta: { filter: 'active' } },
		{ path: '/ended', name: 'ended', component: MeetingsView, meta: { filter: 'ended' } },
		{ path: '/approved', name: 'approved', component: MeetingsView, meta: { filter: 'approved' } },
		{ path: '/meetings/:id', name: 'meeting', component: MeetingDetailView },
		{ path: '/beschluesse', name: 'resolutions', component: ResolutionsView },
		{ path: '/settings', name: 'settings', component: SettingsView },
	],
})
