<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import {
	adminExportUrl,
	deleteAllData,
	errorMessage,
	executeImport,
	fetchSettings,
	saveAgendaMail,
	saveSettings,
	validateImport,
} from './api'
import type { ImportReport, ImportResult, Settings } from './api'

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

// Agenda e-mail template (subject + body), saved via its own Speichern button
const agendaMailSubject = ref('')
const agendaMailBody = ref('')
const savingAgendaMail = ref(false)

async function load() {
	loading.value = true
	error.value = null
	try {
		const s = await fetchSettings()
		settings.value = s
		chairGroup.value = s.chairGroup
		memberGroup.value = s.memberGroup
		pdfFolder.value = s.pdfFolder
		agendaMailSubject.value = s.agendaMailSubject
		agendaMailBody.value = s.agendaMailBody
	} catch (e) {
		error.value = errorMessage(e)
		settings.value = null
	} finally {
		loading.value = false
	}
}

// Open the Nextcloud folder browser (core file picker) to choose a folder;
// the picked path is relative to the user's files root. The picker starts
// at the files root: the configured folder may not exist yet, and a
// non-existent start path would show an empty list.
function pickFolder(onPicked: (relativePath: string) => void) {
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
			onPicked(relative)
		},
		false,
		'httpd/unix-directory',
	)
}

function openFolderPicker() {
	pickFolder((relative) => {
		pdfFolder.value = relative
	})
}

function openImportFolderPicker() {
	pickFolder((relative) => {
		pdfFolderMapping.value = relative
	})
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

async function saveAgendaMailTemplate() {
	actionError.value = null
	notice.value = null
	savingAgendaMail.value = true
	try {
		settings.value = await saveAgendaMail(agendaMailSubject.value, agendaMailBody.value)
		notice.value = 'E-Mail-Vorlage gespeichert.'
	} catch (e) {
		actionError.value = errorMessage(e)
	} finally {
		savingAgendaMail.value = false
	}
}

// --- Data export / import / delete ---

const importFileInput = ref<HTMLInputElement | null>(null)
const importFile = ref<File | null>(null)
const importReport = ref<ImportReport | null>(null)
const importResult = ref<ImportResult | null>(null)
const importDialogOpen = ref(false)
const importBusy = ref(false)
const userMappings = ref<Record<string, string>>({})
const chairGroupMapping = ref('')
const memberGroupMapping = ref('')
const pdfFolderMapping = ref('')
const backupConfirmed = ref(false)

const deleteDialogOpen = ref(false)
const deleteConfirmText = ref('')
const deleteBusy = ref(false)

const sectionLabels: Record<string, string> = {
	meetingTypes: 'Sitzungstypen',
	typeItems: 'Standard-Tagesordnungspunkte',
	meetings: 'Sitzungen',
	agendaItems: 'Tagesordnungspunkte',
	protocolEntries: 'Protokolleinträge',
	resolutions: 'Beschlüsse',
	participants: 'Teilnehmer',
	todos: 'Aufgaben',
	todoAssignees: 'Aufgaben-Zuständige',
	images: 'Bilder',
}

function exportData() {
	actionError.value = null
	notice.value = null
	window.location.href = adminExportUrl()
}

function pickImportFile() {
	importFileInput.value?.click()
}

async function onImportFilePicked(event: Event) {
	const input = event.target as HTMLInputElement
	const file = input.files?.[0]
	input.value = ''
	if (!file) {
		return
	}
	importBusy.value = true
	actionError.value = null
	notice.value = null
	try {
		const report = await validateImport(file)
		importFile.value = file
		importReport.value = report
		importResult.value = null
		userMappings.value = Object.fromEntries(report.users.map((u) => [u.id, u.matchedTargetId ?? '']))
		chairGroupMapping.value = report.groups.chairGroup?.matchedTargetId ?? ''
		memberGroupMapping.value = report.groups.memberGroup?.matchedTargetId ?? ''
		// the PDF folder is mandatory and deliberately NOT prepopulated;
		// the admin picks it explicitly via the folder browser
		pdfFolderMapping.value = ''
		backupConfirmed.value = false
		importDialogOpen.value = true
	} catch (e) {
		actionError.value = errorMessage(e)
	} finally {
		importBusy.value = false
	}
}

// every referenced source user must be mapped before the import may run
const allUsersMapped = computed(() => {
	if (!importReport.value) {
		return false
	}
	return importReport.value.users.every((u) => (userMappings.value[u.id] ?? '') !== '')
})

const canExecuteImport = computed(() => allUsersMapped.value
	&& backupConfirmed.value
	&& pdfFolderMapping.value !== ''
	&& !importBusy.value
	&& importFile.value !== null)

async function runImport() {
	if (!importFile.value || !canExecuteImport.value) {
		return
	}
	importBusy.value = true
	actionError.value = null
	try {
		importResult.value = await executeImport(importFile.value, {
			users: userMappings.value,
			groups: {
				chairGroup: chairGroupMapping.value || null,
				memberGroup: memberGroupMapping.value || null,
			},
			pdfFolder: pdfFolderMapping.value,
		})
		importReport.value = null
		notice.value = 'Import abgeschlossen.'
		await load()
	} catch (e) {
		actionError.value = errorMessage(e)
	} finally {
		importBusy.value = false
	}
}

function closeImportDialog() {
	importDialogOpen.value = false
	importReport.value = null
	importResult.value = null
	importFile.value = null
}

async function runDeleteAll() {
	if (deleteConfirmText.value !== 'LÖSCHEN' || deleteBusy.value) {
		return
	}
	deleteBusy.value = true
	actionError.value = null
	notice.value = null
	try {
		await deleteAllData()
		deleteDialogOpen.value = false
		deleteConfirmText.value = ''
		notice.value = 'Alle Daten wurden gelöscht.'
	} catch (e) {
		actionError.value = errorMessage(e)
	} finally {
		deleteBusy.value = false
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

			<section class="settings-section">
				<h2>E-Mail „Tagesordnung versenden“</h2>
				<div class="field-row">
					<label for="sitzungen-agenda-mail-subject">Betreff</label>
					<input
						id="sitzungen-agenda-mail-subject"
						v-model="agendaMailSubject"
						type="text"
						maxlength="256"
						class="mail-subject-input">
				</div>
				<div class="field-row field-row-top">
					<label for="sitzungen-agenda-mail-body">Text</label>
					<textarea
						id="sitzungen-agenda-mail-body"
						v-model="agendaMailBody"
						rows="12"
						class="mail-body-input" />
				</div>
				<p class="hint">
					Verfügbare Platzhalter: <code>{name}</code> (Name des Empfängers),
					<code>{sendername}</code> (Name der Person, die die Tagesordnung versendet hat),
					<code>{title}</code> (Titel der Sitzung), <code>{date}</code> (Beginn mit Uhrzeit),
					<code>{location}</code> (Ort), <code>{locationLine}</code> (Zeile „Ort: …“, entfällt
					wenn kein Ort gesetzt ist), <code>{url}</code> (Link zur Sitzung).
				</p>
				<NcButton variant="primary" :disabled="savingAgendaMail" @click="saveAgendaMailTemplate">
					Speichern
				</NcButton>
			</section>

			<section class="settings-section">
				<h2>Daten Export und Import</h2>
				<p class="hint">
					Exportiert alle Sitzungsdaten (Sitzungstypen, Sitzungen, Tagesordnungspunkte, Protokolle,
					Beschlüsse, Teilnehmer, Aufgaben, Bilder und lesbare Protokoll-PDFs) als ZIP-Archiv zur
					Übernahme in eine andere Instanz. Audit-Protokolle werden nicht exportiert.
					Beim Import werden vorhandene Daten ersetzt; für jeden referenzierten Benutzer muss ein
					Zielbenutzer gewählt werden.
				</p>
				<div class="export-import-buttons">
					<NcButton variant="primary" @click="exportData">
						Daten exportieren
					</NcButton>
					<NcButton variant="secondary" :disabled="importBusy" @click="pickImportFile">
						Daten importieren
					</NcButton>
					<NcButton variant="error" :disabled="importBusy" @click="deleteDialogOpen = true">
						Alle Daten löschen
					</NcButton>
				</div>
				<input
					ref="importFileInput"
					type="file"
					accept=".zip,application/zip"
					class="import-file-input"
					@change="onImportFilePicked">
			</section>
		</template>

		<!-- Import: validation report, mapping and confirmation -->
		<NcDialog
			:open="importDialogOpen"
			name="Daten importieren"
			size="large"
			:close-on-click-outside="false"
			@update:open="importDialogOpen = $event">
			<div v-if="importResult" class="import-dialog">
				<NcNoteCard type="success">
					Import abgeschlossen.
				</NcNoteCard>
				<ul class="import-counts">
					<li v-for="(count, section) in importResult.counts" :key="section">
						{{ sectionLabels[section] ?? section }}: {{ count }}
					</li>
				</ul>
				<NcNoteCard v-for="(w, i) in importResult.warnings" :key="i" type="warning">
					{{ w }}
				</NcNoteCard>
				<div class="dialog-buttons">
					<NcButton variant="primary" @click="closeImportDialog">
						Schließen
					</NcButton>
				</div>
			</div>
			<div v-else-if="importReport" class="import-dialog">
				<p class="hint">
					Export der Instanz <strong>{{ importReport.instanceUrl ?? 'unbekannt' }}</strong>
					vom {{ importReport.exportedAt ?? 'unbekannt' }}
					(App-Version {{ importReport.appVersion }}, Formatversion {{ importReport.formatVersion }}).
				</p>
				<NcNoteCard v-for="(w, i) in importReport.warnings" :key="i" type="warning">
					{{ w }}
				</NcNoteCard>
				<NcNoteCard type="warning">
					Der Import <strong>ersetzt alle vorhandenen Daten</strong> dieser Instanz
					(inkl. Audit-Protokoll und Bilder). Vorhandene PDF-Dateien in Benutzerordnern
					bleiben erhalten. {{ importReport.pdfsIncluded }} PDF(s) sind im Archiv enthalten.
				</NcNoteCard>
				<ul class="import-counts">
					<li v-for="(count, section) in importReport.counts" :key="section">
						{{ sectionLabels[section] ?? section }}: {{ count }}
					</li>
				</ul>

				<h3>Benutzer zuordnen</h3>
				<p class="hint">
					Für jeden referenzierten Benutzer muss ein Zielbenutzer dieser Instanz gewählt werden.
				</p>
				<div class="mapping-list">
					<div v-for="u in importReport.users" :key="u.id" class="mapping-row">
						<span class="mapping-source">
							{{ u.displayName }} ({{ u.id }})
							<span v-if="!u.existsOnTarget" class="mapping-missing">existiert hier nicht</span>
						</span>
						<select v-model="userMappings[u.id]" class="user-select">
							<option value="" disabled>
								Zielbenutzer wählen …
							</option>
							<option v-for="t in importReport.targetUsers" :key="t.id" :value="t.id">
								{{ t.displayName }} ({{ t.id }})
							</option>
						</select>
					</div>
				</div>

				<h3>Gruppen und Ordner</h3>
				<div class="mapping-row">
					<span class="mapping-source">Vorstandsvorsitzende ({{ importReport.groups.chairGroup?.displayName ?? '–' }})</span>
					<select v-model="chairGroupMapping" class="user-select">
						<option value="">
							– unverändert lassen –
						</option>
						<option v-for="g in importReport.targetGroups" :key="g.id" :value="g.id">
							{{ g.displayName }} ({{ g.id }})
						</option>
					</select>
				</div>
				<div class="mapping-row">
					<span class="mapping-source">Vorstandsmitglieder ({{ importReport.groups.memberGroup?.displayName ?? '–' }})</span>
					<select v-model="memberGroupMapping" class="user-select">
						<option value="">
							– unverändert lassen –
						</option>
						<option v-for="g in importReport.targetGroups" :key="g.id" :value="g.id">
							{{ g.displayName }} ({{ g.id }})
						</option>
					</select>
				</div>
				<div class="mapping-row">
					<span class="mapping-source">Ordner für Protokoll-PDFs <span class="mapping-required">*pflichtfeld</span></span>
					<div class="folder-picker">
						<span class="folder-path">{{ pdfFolderMapping || '–' }}</span>
						<NcButton variant="secondary" @click="openImportFolderPicker">
							Ordner auswählen …
						</NcButton>
					</div>
				</div>

				<label class="backup-confirm">
					<input v-model="backupConfirmed" type="checkbox">
					Ich habe zuvor einen Export dieser Instanz als Backup erstellt.
				</label>
				<p v-if="!allUsersMapped" class="hint mapping-hint">
					Bitte zuerst für alle Benutzer einen Zielbenutzer wählen.
				</p>
				<p v-if="pdfFolderMapping === ''" class="hint mapping-hint">
					Bitte einen Ordner für die Protokoll-PDFs auswählen.
				</p>
				<div class="dialog-buttons">
					<NcButton variant="secondary" :disabled="importBusy" @click="closeImportDialog">
						Abbrechen
					</NcButton>
					<NcButton variant="error" :disabled="!canExecuteImport" @click="runImport">
						{{ importBusy ? 'Import läuft …' : 'Import ausführen (ersetzt alle Daten)' }}
					</NcButton>
				</div>
			</div>
		</NcDialog>

		<!-- Delete all: typed confirmation -->
		<NcDialog
			:open="deleteDialogOpen"
			name="Alle Daten löschen"
			@update:open="deleteDialogOpen = $event">
			<div class="import-dialog">
				<NcNoteCard type="error">
					Diese Aktion löscht <strong>alle Sitzungsdaten unwiderruflich</strong>:
					Sitzungen, Tagesordnungspunkte, Protokolle, Beschlüsse, Teilnehmer, Aufgaben,
					Bilder und das Audit-Protokoll. Die Einstellungen (Gruppen, PDF-Ordner) bleiben
					erhalten. Vorhandene PDF-Dateien in Benutzerordnern werden nicht gelöscht.
				</NcNoteCard>
				<p class="hint">
					Zur Bestätigung bitte <strong>LÖSCHEN</strong> eingeben:
				</p>
				<input v-model="deleteConfirmText"
					type="text"
					class="user-select delete-confirm-input"
					autocomplete="off">
				<div class="dialog-buttons">
					<NcButton variant="secondary" :disabled="deleteBusy" @click="deleteDialogOpen = false">
						Abbrechen
					</NcButton>
					<NcButton variant="error" :disabled="deleteConfirmText !== 'LÖSCHEN' || deleteBusy" @click="runDeleteAll">
						{{ deleteBusy ? 'Löscht …' : 'Endgültig löschen' }}
					</NcButton>
				</div>
			</div>
		</NcDialog>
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

.field-row-top {
	align-items: flex-start;
}

.field-row-top label {
	padding-top: 8px;
}

.mail-subject-input {
	flex: 1;
	max-width: 560px;
}

.mail-body-input {
	flex: 1;
	max-width: 560px;
	font-family: monospace;
	font-size: 13px;
	resize: vertical;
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

.export-import-buttons {
	display: flex;
	flex-wrap: wrap;
	gap: 12px;
}

.import-file-input {
	display: none;
}

.import-dialog {
	display: flex;
	flex-direction: column;
	gap: 12px;
	min-width: 320px;
	max-width: 860px;
	padding-bottom: 8px;
}

.import-dialog h3 {
	margin: 8px 0 0;
	font-size: 15px;
}

.import-counts {
	margin: 0;
	padding-left: 20px;
	font-size: 13px;
	color: var(--color-text-maxcontrast);
}

/* no height limit: the dialog grows to fit the content without scrolling */
.mapping-list {
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.mapping-row {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
}

.mapping-source {
	font-size: 13px;
}

.mapping-required {
	color: var(--sitzungen-error);
	font-size: 12px;
}

.mapping-missing {
	display: block;
	color: var(--sitzungen-error);
	font-size: 12px;
}

.mapping-hint {
	color: var(--sitzungen-error);
}

.backup-confirm {
	display: flex;
	align-items: center;
	gap: 8px;
	font-size: 13px;
	cursor: pointer;
}

.dialog-buttons {
	display: flex;
	justify-content: flex-end;
	gap: 12px;
	margin-top: 8px;
}

.delete-confirm-input {
	min-width: 200px;
}
</style>
