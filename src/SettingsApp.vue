<script setup lang="ts">
import { onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { errorMessage, fetchSettings, saveSettings } from './api'
import type { Settings } from './api'

type OcFilePicker = (title: string, callback: (path: string) => void, multiselect?: boolean, mimetype?: string | string[], modal?: boolean, type?: string, path?: string) => void

const settings = ref<Settings | null>(null)
const loading = ref(true)
const error = ref<string | null>(null)
const actionError = ref<string | null>(null)
const notice = ref<string | null>(null)

// Scalar form state (groups + PDF folder), saved via the Speichern button
const chairGroup = ref('')
const memberGroup = ref('')
const pdfFolder = ref('')
const savingScalars = ref(false)

async function load() {
	loading.value = true
	error.value = null
	try {
		const s = await fetchSettings()
		settings.value = s
		chairGroup.value = s.chairGroup
		memberGroup.value = s.memberGroup
		pdfFolder.value = s.pdfFolder
	} catch (e) {
		error.value = errorMessage(e)
		settings.value = null
	} finally {
		loading.value = false
	}
}

// Open the Nextcloud folder browser (core file picker) to choose the PDF
// destination folder; the picked path is relative to the user's files root.
// The picker starts at the files root: the configured folder may not exist
// yet, and a non-existent start path would show an empty list.
function openFolderPicker() {
	const oc = (window as unknown as { OC?: { dialogs?: { filepicker?: OcFilePicker } } }).OC
	if (!oc?.dialogs?.filepicker) {
		actionError.value = 'Die Dateiauswahl ist auf dieser Seite nicht verfügbar.'
		return
	}
	oc.dialogs.filepicker(
		'Ordner für Protokoll-PDFs auswählen',
		(path: string) => {
			const relative = path.replace(/^\/+/, '')
			if (relative === '') {
				actionError.value = 'Bitte einen Unterordner auswählen – der Wurzelordner ist nicht erlaubt.'
				return
			}
			actionError.value = null
			pdfFolder.value = relative
		},
		false,
		'httpd/unix-directory',
	)
}

async function saveScalars() {
	actionError.value = null
	notice.value = null
	savingScalars.value = true
	try {
		settings.value = await saveSettings(chairGroup.value, memberGroup.value, pdfFolder.value)
		notice.value = 'Einstellungen gespeichert.'
	} catch (e) {
		actionError.value = errorMessage(e)
	} finally {
		savingScalars.value = false
	}
}

onMounted(() => {
	load()
})
</script>

<template>
	<div class="settings-app">
		<NcNoteCard v-if="error" type="error">
			{{ error }}
		</NcNoteCard>

		<div v-if="loading" class="detail-loading">
			<NcLoadingIcon :size="32" />
			Einstellungen werden geladen …
		</div>

		<template v-if="settings">
			<NcNoteCard v-if="actionError" type="error">
				{{ actionError }}
			</NcNoteCard>
			<NcNoteCard v-if="notice" type="success">
				{{ notice }}
			</NcNoteCard>

			<section class="settings-section">
				<h2>Gruppen und Ablage</h2>
				<div class="field-row">
					<label for="sitzungen-chair-group">Gruppe für Vorstandsvorsitzende</label>
					<select id="sitzungen-chair-group" v-model="chairGroup" class="user-select">
						<option v-for="g in settings.groups" :key="g.id" :value="g.id">
							{{ g.displayName }}
						</option>
					</select>
				</div>
				<div class="field-row">
					<label for="sitzungen-member-group">Gruppe für Vorstandsmitglieder</label>
					<select id="sitzungen-member-group" v-model="memberGroup" class="user-select">
						<option v-for="g in settings.groups" :key="g.id" :value="g.id">
							{{ g.displayName }}
						</option>
					</select>
				</div>
				<div class="field-row">
					<span class="field-label">Ordner für Protokoll-PDFs</span>
					<div class="folder-picker">
						<span class="folder-path">{{ pdfFolder || '–' }}</span>
						<NcButton variant="secondary" @click="openFolderPicker">
							Ordner auswählen …
						</NcButton>
					</div>
				</div>
				<p class="hint">
					Der Ordner wird in den Dateien des genehmigenden Benutzers angelegt.
					Die Sitzungstypen werden in der App unter „Einstellungen“ verwaltet.
				</p>
				<NcButton variant="primary" :disabled="savingScalars" @click="saveScalars">
					Speichern
				</NcButton>
			</section>
		</template>
	</div>
</template>

<style scoped>
.settings-app {
	max-width: 900px;
	padding: 20px;
}

.detail-loading {
	display: flex;
	align-items: center;
	gap: 8px;
	margin: 16px 0;
}

.settings-section {
	padding: 20px 0;
	border-bottom: 1px solid var(--color-border);
}

.settings-section:last-of-type {
	border-bottom: none;
}

.settings-section h2 {
	margin: 0 0 12px;
	font-size: 18px;
}

.hint {
	color: var(--color-text-maxcontrast);
	font-size: 13px;
	margin: 8px 0 12px;
}

.field-row {
	display: flex;
	align-items: center;
	gap: 16px;
	margin-bottom: 12px;
}

.field-row label,
.field-row .field-label {
	font-weight: bold;
	min-width: 260px;
}

.folder-picker {
	display: flex;
	align-items: center;
	gap: 12px;
}

.folder-path {
	font-family: var(--font-face-monospace, monospace);
	font-size: 14px;
	padding: 6px 10px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	background: var(--color-background-dark);
	min-width: 200px;
}

/* reset Nextcloud core server.css global input/select widths */
.user-select {
	padding: 6px 10px;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large);
	background: var(--color-main-background);
	color: var(--color-main-text);
	font-size: 14px;
	width: auto;
	min-height: 0;
	min-width: 260px;
}
</style>
