<script setup lang="ts">
import { nextTick, onMounted, ref } from 'vue'
import NcDateTimePicker from '@nextcloud/vue/components/NcDateTimePicker'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import ProtocolEditor from '../components/ProtocolEditor.vue'
import {
	createType,
	createTypeItem,
	deleteType,
	deleteTypeItem,
	errorMessage,
	fetchSettings,
	reorderTypeItems,
	reorderTypes,
	updateType,
	updateTypeItem,
	updateTypeItemDetails,
} from '../api'
import type { MeetingType, Settings, TypeItem } from '../api'

const settings = ref<Settings | null>(null)
const loading = ref(true)
const error = ref<string | null>(null)
const actionError = ref<string | null>(null)
const notice = ref<string | null>(null)
const busy = ref<string | null>(null)

const newTypeName = ref('')
const newItemTitles = ref<Record<number, string>>({})

// Last persisted default time per type, to avoid duplicate saves
// (the picker emits several events per interaction)
const savedTimes = ref<Record<number, string | null>>({})

// Drag & drop state, same handle-arming pattern as the agenda items
const typeDragArmed = ref<number | null>(null)
const typeDragIndex = ref<number | null>(null)
const typeDragOver = ref<number | null>(null)
const itemDragTypeId = ref<number | null>(null)
const itemDragArmed = ref<number | null>(null)
const itemDragIndex = ref<number | null>(null)
const itemDragOver = ref<number | null>(null)

async function load(silent = false) {
	if (!silent) {
		loading.value = true
		error.value = null
	}
	try {
		const s = await fetchSettings()
		for (const t of s.types) {
			savedTimes.value[t.id] = t.defaultTime
		}
		settings.value = s
	} catch (e) {
		if (!silent) {
			error.value = errorMessage(e)
			settings.value = null
		}
	} finally {
		if (!silent) {
			loading.value = false
		}
	}
}

async function runAction(key: string, fn: () => Promise<unknown>) {
	actionError.value = null
	notice.value = null
	busy.value = key
	try {
		await fn()
		await load(true)
	} catch (e) {
		actionError.value = errorMessage(e)
		await load(true)
	} finally {
		busy.value = null
	}
}

async function submitType() {
	const name = newTypeName.value.trim()
	if (!name || busy.value !== null) {
		return
	}
	await runAction('typeCreate', async () => {
		await createType(name, null, null)
		newTypeName.value = ''
	})
}

async function saveType(type: MeetingType) {
	if (busy.value !== null) {
		return
	}
	await runAction('typeUpdate', () => updateType(type.id, type.name, type.defaultLocation, type.defaultTime))
}

// Model value for the time picker: the API time ('HH:MM:SS') as a Date with
// local components, so the picker (which works in the browser timezone)
// displays the stored wall time as-is
function typeTimeDate(type: MeetingType): Date | null {
	if (!type.defaultTime) {
		return null
	}
	const [hours, minutes] = type.defaultTime.split(':').map(Number)
	return new Date(1970, 0, 1, hours, minutes)
}

function toTimeString(value: Date | [Date, Date] | null): string | null {
	const date = Array.isArray(value) ? value[0] : value
	if (!(date instanceof Date)) {
		return null
	}
	const pad = (n: number) => String(n).padStart(2, '0')
	return `${pad(date.getHours())}:${pad(date.getMinutes())}`
}

function onTypeTimeInput(type: MeetingType, value: Date | [Date, Date] | null) {
	type.defaultTime = toTimeString(value)
}

// Save the default time; deduplicated because the picker emits several
// events (update, closed, blur, text-submit) per interaction. Skipped while
// another action is busy – a later event retries the save.
async function saveTypeTime(type: MeetingType) {
	await nextTick()
	const time = type.defaultTime
	if (busy.value !== null || savedTimes.value[type.id] === time) {
		return
	}
	await saveType(type)
	savedTimes.value[type.id] = time
}

async function removeType(type: MeetingType) {
	await runAction('typeDelete', () => deleteType(type.id))
}

async function submitItem(type: MeetingType) {
	const title = (newItemTitles.value[type.id] ?? '').trim()
	if (!title || busy.value !== null) {
		return
	}
	await runAction('itemCreate', async () => {
		await createTypeItem(type.id, title)
		newItemTitles.value[type.id] = ''
	})
}

async function removeItem(item: TypeItem) {
	await runAction('itemDelete', () => deleteTypeItem(item.id))
}

// Inline title editing for default items
const editingItemId = ref<number | null>(null)
const editingItemTitle = ref('')

async function startItemEdit(item: TypeItem) {
	editingItemId.value = item.id
	editingItemTitle.value = item.title
	await nextTick()
	const input = document.querySelector<HTMLInputElement>('.item-edit-input')
	input?.focus()
	input?.select()
}

function cancelItemEdit() {
	editingItemId.value = null
	editingItemTitle.value = ''
}

async function saveItemEdit(item: TypeItem) {
	if (editingItemId.value !== item.id || busy.value !== null) {
		return
	}
	const title = editingItemTitle.value.trim()
	if (!title || title === item.title) {
		cancelItemEdit()
		return
	}
	cancelItemEdit()
	await runAction('itemUpdate', () => updateTypeItem(item.id, title))
}

// Default rich text details per line item: shown/hidden via the eye
// toggle, saved debounced after typing stops and immediately on blur.
// Drafts are kept across background reloads so in-progress text is
// never clobbered.
const openDetails = ref<Record<number, boolean>>({})
const detailsDrafts = ref<Record<number, string>>({})
const detailsSaveTimers = new Map<number, ReturnType<typeof setTimeout>>()

function detailsHtml(item: TypeItem): string {
	return detailsDrafts.value[item.id] ?? item.details ?? ''
}

function toggleDetails(item: TypeItem) {
	openDetails.value[item.id] = !openDetails.value[item.id]
	if (openDetails.value[item.id] && detailsDrafts.value[item.id] === undefined) {
		detailsDrafts.value[item.id] = item.details ?? ''
	}
}

async function saveDetails(item: TypeItem) {
	detailsSaveTimers.delete(item.id)
	const html = (detailsDrafts.value[item.id] ?? '').trim()
	// strip tags to detect an emptied editor; content that only
	// contains an image is not empty
	const isEmpty = html.replace(/<[^>]*>/g, '').trim() === '' && !/<img[\s>]/i.test(html)
	try {
		const updated = await updateTypeItemDetails(item.id, isEmpty ? '' : html)
		item.details = updated.details
		actionError.value = null
	} catch (e) {
		actionError.value = errorMessage(e)
	}
}

function onDetailsUpdate(item: TypeItem, html: string) {
	detailsDrafts.value[item.id] = html
	const pending = detailsSaveTimers.get(item.id)
	if (pending !== undefined) {
		clearTimeout(pending)
	}
	detailsSaveTimers.set(item.id, setTimeout(() => {
		saveDetails(item)
	}, 1000))
}

function onDetailsSave(item: TypeItem) {
	const pending = detailsSaveTimers.get(item.id)
	if (pending !== undefined) {
		clearTimeout(pending)
		detailsSaveTimers.delete(item.id)
		saveDetails(item)
	}
}

function armTypeDrag(type: MeetingType) {
	typeDragArmed.value = type.id
}

function resetTypeDrag() {
	typeDragArmed.value = null
	typeDragIndex.value = null
	typeDragOver.value = null
}

function onTypeDragStart(event: DragEvent, index: number) {
	if (typeDragArmed.value !== settings.value?.types[index]?.id) {
		event.preventDefault()
		return
	}
	typeDragIndex.value = index
	if (event.dataTransfer) {
		event.dataTransfer.effectAllowed = 'move'
		event.dataTransfer.setData('text/plain', String(index))
	}
}

function onTypeDragOver(event: DragEvent, index: number) {
	if (typeDragIndex.value === null) {
		return
	}
	event.preventDefault()
	if (event.dataTransfer) {
		event.dataTransfer.dropEffect = 'move'
	}
	typeDragOver.value = index
}

async function onTypeDrop(event: DragEvent, index: number) {
	event.preventDefault()
	const from = typeDragIndex.value
	resetTypeDrag()
	if (from === null || from === index || !settings.value) {
		return
	}
	const arr = settings.value.types.slice()
	const moved = arr.splice(from, 1)
	arr.splice(index, 0, ...moved)
	settings.value.types = arr
	await runAction('typeReorder', () => reorderTypes(arr.map((t) => t.id)))
}

function armItemDrag(typeId: number, item: TypeItem) {
	itemDragTypeId.value = typeId
	itemDragArmed.value = item.id
}

function resetItemDrag() {
	itemDragTypeId.value = null
	itemDragArmed.value = null
	itemDragIndex.value = null
	itemDragOver.value = null
}

function onItemDragStart(event: DragEvent, typeId: number, index: number) {
	const type = settings.value?.types.find((t) => t.id === typeId)
	if (itemDragTypeId.value !== typeId || itemDragArmed.value !== type?.items[index]?.id) {
		event.preventDefault()
		return
	}
	itemDragIndex.value = index
	if (event.dataTransfer) {
		event.dataTransfer.effectAllowed = 'move'
		event.dataTransfer.setData('text/plain', String(index))
	}
}

function onItemDragOver(event: DragEvent, typeId: number, index: number) {
	if (itemDragTypeId.value !== typeId || itemDragIndex.value === null) {
		return
	}
	event.preventDefault()
	if (event.dataTransfer) {
		event.dataTransfer.dropEffect = 'move'
	}
	itemDragOver.value = index
}

async function onItemDrop(event: DragEvent, typeId: number, index: number) {
	event.preventDefault()
	const from = itemDragIndex.value
	const activeTypeId = itemDragTypeId.value
	resetItemDrag()
	if (from === null || from === index || activeTypeId !== typeId || !settings.value) {
		return
	}
	const type = settings.value.types.find((t) => t.id === typeId)
	if (!type) {
		return
	}
	const arr = type.items.slice()
	const moved = arr.splice(from, 1)
	arr.splice(index, 0, ...moved)
	type.items = arr
	await runAction('itemReorder', () => reorderTypeItems(typeId, arr.map((i) => i.id)))
}

onMounted(() => {
	load()
})
</script>

<template>
	<div class="settings-view">
		<h2>Einstellungen</h2>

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
				<h3>Sitzungstypen</h3>
				<p class="hint">
					Typen legen bei der Erstellung einer neuen Sitzung die Standard-Tagesordnung, den Standard-Ort und die Standard-Uhrzeit fest.
					Namen, Standard-Ort und Standard-Uhrzeit direkt in der Zeile bearbeiten (Übernehmen mit Enter oder Klick außerhalb).
				</p>
				<ul class="settings-list">
					<li v-for="(type, index) in settings.types" :key="type.id" class="type-entry">
						<div
							class="row type-row"
							:class="{
								dragging: typeDragIndex === index,
								'drag-over': typeDragOver === index && typeDragIndex !== null && typeDragIndex !== index,
							}"
							:draggable="typeDragArmed === type.id"
							@dragstart="onTypeDragStart($event, index)"
							@dragover="onTypeDragOver($event, index)"
							@drop="onTypeDrop($event, index)"
							@dragend="resetTypeDrag"
							@mouseup="typeDragArmed = null">
							<div class="type-fields">
								<input
									v-model="type.name"
									class="row-input name-input"
									type="text"
									maxlength="256"
									aria-label="Typname"
									:disabled="busy !== null"
									@change="saveType(type)"
									@keydown.enter.prevent="saveType(type)">
								<div class="type-meta">
									<label class="meta-field">
										<span>Ort:</span>
										<input
											v-model="type.defaultLocation"
											class="row-input location-input"
											type="text"
											maxlength="256"
											placeholder="–"
											aria-label="Standard-Ort"
											:disabled="busy !== null"
											@change="saveType(type)"
											@keydown.enter.prevent="saveType(type)">
									</label>
									<label class="meta-field">
										<span>Beginn:</span>
										<NcDateTimePicker
											:model-value="typeTimeDate(type)"
											type="time"
											class="time-picker"
											aria-label="Standard-Uhrzeit"
											:disabled="busy !== null"
											:clearable="true"
											:minute-step="5"
											placeholder="–"
											@update:model-value="onTypeTimeInput(type, $event)"
											@closed="saveTypeTime(type)"
											@text-submit="saveTypeTime(type)"
											@blur="saveTypeTime(type)"
											@cleared="saveTypeTime(type)" />
									</label>
								</div>
							</div>
							<button
								type="button"
								class="icon-btn drag-handle"
								:title="`Typ ${index + 1} verschieben`"
								@mousedown="armTypeDrag(type)">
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
								type="button"
								class="icon-btn delete-btn"
								:title="`Typ ${index + 1} löschen`"
								@click="removeType(type)">
								<svg width="16"
									height="16"
									viewBox="0 0 24 24"
									fill="currentColor"
									aria-hidden="true">
									<path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z" />
								</svg>
							</button>
						</div>

						<ul class="item-list">
							<li
								v-for="(item, itemIndex) in type.items"
								:key="item.id"
								class="row item-row"
								:class="{
									dragging: itemDragTypeId === type.id && itemDragIndex === itemIndex,
									'drag-over': itemDragTypeId === type.id && itemDragOver === itemIndex && itemDragIndex !== itemIndex,
								}"
								:draggable="itemDragTypeId === type.id && itemDragArmed === item.id"
								@dragstart="onItemDragStart($event, type.id, itemIndex)"
								@dragover="onItemDragOver($event, type.id, itemIndex)"
								@drop="onItemDrop($event, type.id, itemIndex)"
								@dragend="resetItemDrag"
								@mouseup="itemDragArmed = null">
								<span class="pos">{{ itemIndex + 1 }}.</span>
								<input
									v-if="editingItemId === item.id"
									v-model="editingItemTitle"
									class="item-edit-input"
									type="text"
									maxlength="256"
									aria-label="Punkt bearbeiten"
									:disabled="busy !== null"
									@keydown.enter.prevent="saveItemEdit(item)"
									@keydown.esc.prevent="cancelItemEdit"
									@blur="saveItemEdit(item)">
								<span v-else class="item-title">{{ item.title }}</span>
								<button
									type="button"
									class="icon-btn drag-handle"
									:title="`Punkt ${itemIndex + 1} verschieben`"
									@mousedown="armItemDrag(type.id, item)">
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
									type="button"
									class="icon-btn edit-btn"
									:title="`Punkt ${itemIndex + 1} bearbeiten`"
									:disabled="busy !== null"
									@click="startItemEdit(item)">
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
									:class="{ 'is-open': openDetails[item.id] }"
									:title="`Details zu Punkt ${itemIndex + 1} ${openDetails[item.id] ? 'ausblenden' : 'einblenden'}`"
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
									type="button"
									class="icon-btn delete-btn"
									:title="`Punkt ${itemIndex + 1} löschen`"
									@click="removeItem(item)">
									<svg width="16"
										height="16"
										viewBox="0 0 24 24"
										fill="currentColor"
										aria-hidden="true">
										<path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z" />
									</svg>
								</button>
								<div v-if="openDetails[item.id]" class="item-details">
									<ProtocolEditor
										:model-value="detailsHtml(item)"
										:editable="true"
										@update:model-value="onDetailsUpdate(item, $event)"
										@save="onDetailsSave(item)"
										@error="actionError = $event" />
								</div>
							</li>
							<li class="new-item-wrapper">
								<div class="row new-item-row">
									<span class="pos">{{ type.items.length + 1 }}.</span>
									<input
										v-model="newItemTitles[type.id]"
										class="new-item-input"
										type="text"
										placeholder="Neuen Punkt hinzufügen"
										:disabled="busy !== null"
										@keydown.enter.prevent="submitItem(type)">
								</div>
								<button
									type="button"
									class="icon-btn add-btn"
									title="Punkt hinzufügen"
									:disabled="busy !== null || !(newItemTitles[type.id] ?? '').trim()"
									@click="submitItem(type)">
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
					</li>
					<li class="new-item-wrapper">
						<div class="row new-item-row">
							<input
								v-model="newTypeName"
								class="new-item-input"
								type="text"
								placeholder="Neuen Typ hinzufügen"
								:disabled="busy !== null"
								@keydown.enter.prevent="submitType">
						</div>
						<button
							type="button"
							class="icon-btn add-btn"
							title="Typ hinzufügen"
							:disabled="busy !== null || !newTypeName.trim()"
							@click="submitType">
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
			</section>
		</template>
	</div>
</template>

<style scoped>
.settings-view {
	max-width: 900px;
	padding: 16px 20px;
}

.settings-view h2 {
	/* top margin matches the other list pages so the title clears the
	   floating sidebar toggle button */
	margin: 24px 0 12px;
}

.detail-loading {
	display: flex;
	align-items: center;
	gap: 8px;
	margin: 16px 0;
}

.settings-section h3 {
	margin: 0 0 12px;
	font-size: 18px;
}

.hint {
	color: var(--color-text-maxcontrast);
	font-size: 13px;
	margin: 8px 0 12px;
}

.settings-list,
.item-list {
	list-style: none;
	margin: 0;
	padding: 0;
}

.item-list {
	margin: 6px 0 10px 34px;
	padding-left: 14px;
	border-left: 2px solid var(--color-border);
}

.row {
	display: flex;
	align-items: center;
	gap: 10px;
	padding: 8px 14px;
	min-height: 40px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	margin-bottom: 6px;
	background: var(--color-main-background);
}

.row.dragging {
	opacity: 0.5;
}

.row.drag-over {
	outline: 2px dashed var(--color-primary);
	outline-offset: -2px;
}

.pos {
	flex-shrink: 0;
	min-width: 22px;
	text-align: right;
	font-size: 13px;
	color: var(--color-text-maxcontrast);
}

.row-input {
	border: none;
	background: transparent;
	padding: 4px 0;
	font-size: 14px;
	color: var(--color-main-text);
	outline: none;
	min-height: 0;
	width: auto;
	cursor: text;
}

.row-input:focus {
	border-bottom: 1px solid var(--color-primary);
}

.type-fields {
	flex: 1 1 auto;
	display: flex;
	flex-direction: column;
	gap: 2px;
	min-width: 0;
}

.name-input {
	width: 100%;
	min-width: 120px;
	font-size: 15px;
	font-weight: 600;
}

.type-meta {
	display: flex;
	align-items: center;
	gap: 24px;
	font-size: 13px;
	color: var(--color-text-maxcontrast);
}

.meta-field {
	display: flex;
	align-items: center;
	gap: 6px;
	min-width: 0;
}

.location-input {
	flex: 0 1 220px;
	min-width: 80px;
	color: var(--color-text-maxcontrast);
}

.time-picker {
	width: 150px;
}

.time-picker :deep(input) {
	width: 100%;
	min-height: 0;
	padding: 4px 8px;
	font-size: 13px;
}

.item-title {
	flex: 1;
	min-width: 0;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
	font-size: 14px;
}

/* the details editor wraps onto its own line below the item row */
.item-row {
	flex-wrap: wrap;
}

.item-details {
	flex-basis: 100%;
	margin: 6px 0 2px 32px;
}

.details-btn.is-open {
	color: var(--color-primary);
}

.item-edit-input {
	flex: 1;
	min-width: 0;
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
	cursor: text;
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
</style>
