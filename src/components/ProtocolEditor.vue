<script setup lang="ts">
import { onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { EditorContent, useEditor } from '@tiptap/vue-3'
import StarterKit from '@tiptap/starter-kit'
import Image from '@tiptap/extension-image'
import { Table, TableRow, TableCell, TableHeader } from '@tiptap/extension-table'
import { errorMessage, uploadProtocolEntryImage } from '../api'

const props = defineProps<{
	/** HTML content of the protocol entry */
	modelValue: string
	/** false renders the read-only view instead of the editor */
	editable: boolean
	/**
	 * Ensures a protocol entry exists on the server and returns its id.
	 * Required before the first image upload: new entries are created
	 * on demand because the upload endpoint needs an entry id.
	 * Optional: without it the image toolbar button is hidden (used
	 * when the editor edits something other than a protocol entry,
	 * e.g. line item details).
	 */
	ensureEntry?(): Promise<number>
}>()

const emit = defineEmits<{
	'update:modelValue': [value: string]
	/** the editor lost focus: save pending changes immediately */
	save: []
	/** user-readable error message (e.g. failed image upload) */
	error: [message: string]
}>()

// Link and Underline are bundled in StarterKit v3; links must not open
// on click while editing. Heading levels are remapped one step down
// (toolbar H1 -> h2, H2 -> h3, H3 -> h4): entry headings must stay
// below the document title size in the generated PDF, where a real
// h1 would render larger than the title itself.
const editor = useEditor({
	content: props.modelValue,
	editable: props.editable,
	extensions: [
		StarterKit.configure({
			link: {
				openOnClick: false,
			},
		}),
		Image,
		Table.configure({
			resizable: false,
		}),
		TableRow,
		TableCell,
		TableHeader,
	],
	onUpdate: () => {
		emit('update:modelValue', editor.value?.getHTML() ?? '')
	},
	onBlur: () => {
		emit('save')
	},
})

// Toolbar active states, refreshed on every editor transaction
const active = reactive<Record<string, boolean>>({})

function refreshActive() {
	const e = editor.value
	if (!e) {
		return
	}
	active.bold = e.isActive('bold')
	active.italic = e.isActive('italic')
	active.underline = e.isActive('underline')
	active.strike = e.isActive('strike')
	active.heading1 = e.isActive('heading', { level: 2 })
	active.heading2 = e.isActive('heading', { level: 3 })
	active.heading3 = e.isActive('heading', { level: 4 })
	active.bulletList = e.isActive('bulletList')
	active.orderedList = e.isActive('orderedList')
	active.blockquote = e.isActive('blockquote')
	active.code = e.isActive('code')
	active.link = e.isActive('link')
	active.table = e.isActive('table')
}

watch(editor, (e) => {
	if (!e) {
		return
	}
	e.on('transaction', refreshActive)
	refreshActive()
}, { immediate: true })

watch(() => props.editable, (editable) => {
	editor.value?.setEditable(editable)
})

// External content changes (e.g. initial load) go into the editor, but
// never while it is focused (cursor preservation) and never for changes
// the editor itself emitted (avoids feedback loops).
watch(() => props.modelValue, (value) => {
	const e = editor.value
	if (!e || e.isFocused || value === e.getHTML()) {
		return
	}
	e.commands.setContent(value)
})

onMounted(() => {
	document.addEventListener('click', onDocumentClick)
	document.addEventListener('keydown', onDocumentKeydown)
})

onUnmounted(() => {
	document.removeEventListener('click', onDocumentClick)
	document.removeEventListener('keydown', onDocumentKeydown)
})

function toggleLink() {
	const e = editor.value
	if (!e) {
		return
	}
	if (e.isActive('link')) {
		e.chain().focus().unsetLink().run()
		return
	}
	const url = window.prompt('Link-URL eingeben (z. B. https://example.com)')
	if (url !== null && url.trim() !== '') {
		e.chain().focus().setLink({ href: url.trim() }).run()
	}
}

const fileInput = ref<HTMLInputElement | null>(null)
const uploading = ref(false)
const tableMenuOpen = ref(false)

// Right-click context menu state (shown when right-clicking inside a table)
const contextMenuVisible = ref(false)
const contextMenuX = ref(0)
const contextMenuY = ref(0)

function insertTable(rows: number, cols: number) {
	editor.value?.chain().focus().insertTable({ rows, cols, withHeaderRow: true }).run()
}

// Close the table dropdown when clicking outside
function onDocumentClick(event: MouseEvent) {
	const target = event.target as HTMLElement
	if (!target.closest('.toolbar-dropdown')) {
		tableMenuOpen.value = false
	}
	if (!target.closest('.table-context-menu')) {
		contextMenuVisible.value = false
	}
}

function onDocumentKeydown(event: KeyboardEvent) {
	if (event.key === 'Escape') {
		contextMenuVisible.value = false
		tableMenuOpen.value = false
	}
}

// Right-click inside a table cell opens the table context menu at the
// mouse position instead of the browser's default context menu.
function onEditorContextMenu(event: MouseEvent) {
	const e = editor.value
	if (!e || !e.isActive('table')) {
		return
	}
	event.preventDefault()
	contextMenuX.value = event.clientX
	contextMenuY.value = event.clientY
	contextMenuVisible.value = true
}

function pickImage() {
	fileInput.value?.click()
}

async function onImagePicked(event: Event) {
	const input = event.target as HTMLInputElement
	const file = input.files?.[0]
	// reset so picking the same file again triggers another change event
	input.value = ''
	if (!file || !props.ensureEntry) {
		return
	}
	uploading.value = true
	try {
		const entryId = await props.ensureEntry()
		const image = await uploadProtocolEntryImage(entryId, file)
		editor.value?.chain().focus().setImage({ src: image.url }).run()
	} catch (e) {
		emit('error', errorMessage(e))
	} finally {
		uploading.value = false
	}
}
</script>

<template>
	<div class="protocol-editor">
		<template v-if="editable">
			<div class="editor-toolbar">
				<button
					type="button"
					class="toolbar-btn"
					:class="{ 'is-active': active.bold }"
					title="Fett"
					@mousedown.prevent
					@click="editor?.chain().focus().toggleBold().run()">
					<strong>B</strong>
				</button>
				<button
					type="button"
					class="toolbar-btn"
					:class="{ 'is-active': active.italic }"
					title="Kursiv"
					@mousedown.prevent
					@click="editor?.chain().focus().toggleItalic().run()">
					<em>I</em>
				</button>
				<button
					type="button"
					class="toolbar-btn"
					:class="{ 'is-active': active.underline }"
					title="Unterstrichen"
					@mousedown.prevent
					@click="editor?.chain().focus().toggleUnderline().run()">
					<u>U</u>
				</button>
				<button
					type="button"
					class="toolbar-btn"
					:class="{ 'is-active': active.strike }"
					title="Durchgestrichen"
					@mousedown.prevent
					@click="editor?.chain().focus().toggleStrike().run()">
					<s>S</s>
				</button>
				<button
					type="button"
					class="toolbar-btn"
					:class="{ 'is-active': active.heading1 }"
					title="Überschrift 1"
					@mousedown.prevent
					@click="editor?.chain().focus().toggleHeading({ level: 2 }).run()">
					H1
				</button>
				<button
					type="button"
					class="toolbar-btn"
					:class="{ 'is-active': active.heading2 }"
					title="Überschrift 2"
					@mousedown.prevent
					@click="editor?.chain().focus().toggleHeading({ level: 3 }).run()">
					H2
				</button>
				<button
					type="button"
					class="toolbar-btn"
					:class="{ 'is-active': active.heading3 }"
					title="Überschrift 3"
					@mousedown.prevent
					@click="editor?.chain().focus().toggleHeading({ level: 4 }).run()">
					H3
				</button>
				<button
					type="button"
					class="toolbar-btn"
					:class="{ 'is-active': active.bulletList }"
					title="Aufzählung"
					@mousedown.prevent
					@click="editor?.chain().focus().toggleBulletList().run()">
					&bull;
				</button>
				<button
					type="button"
					class="toolbar-btn"
					:class="{ 'is-active': active.orderedList }"
					title="Nummerierte Liste"
					@mousedown.prevent
					@click="editor?.chain().focus().toggleOrderedList().run()">
					1.
				</button>
				<button
					type="button"
					class="toolbar-btn"
					:class="{ 'is-active': active.blockquote }"
					title="Zitat"
					@mousedown.prevent
					@click="editor?.chain().focus().toggleBlockquote().run()">
					&bdquo;
				</button>
				<button
					type="button"
					class="toolbar-btn"
					:class="{ 'is-active': active.code }"
					title="Code"
					@mousedown.prevent
					@click="editor?.chain().focus().toggleCode().run()">
					Code
				</button>
				<button
					type="button"
					class="toolbar-btn"
					:class="{ 'is-active': active.link }"
					title="Link"
					@mousedown.prevent
					@click="toggleLink">
					Link
				</button>
				<button
					v-if="ensureEntry"
					type="button"
					class="toolbar-btn"
					title="Bild einfügen"
					:disabled="uploading"
					@mousedown.prevent
					@click="pickImage">
					{{ uploading ? 'Bild wird hochgeladen …' : 'Bild' }}
				</button>
				<!-- Table dropdown -->
				<div class="toolbar-dropdown">
					<button
						type="button"
						class="toolbar-btn"
						:class="{ 'is-active': active.table }"
						title="Tabelle"
						@mousedown.prevent
						@click="tableMenuOpen = !tableMenuOpen">
						Tabelle ▾
					</button>
					<div v-if="tableMenuOpen" class="toolbar-dropdown-menu">
						<template v-if="!active.table">
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="insertTable(3, 3); tableMenuOpen = false">
								Tabelle einfügen (3×3)
							</button>
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="insertTable(2, 2); tableMenuOpen = false">
								Tabelle einfügen (2×2)
							</button>
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="insertTable(4, 2); tableMenuOpen = false">
								Tabelle einfügen (4×2)
							</button>
						</template>
						<template v-else>
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="editor?.chain().focus().addColumnBefore().run(); tableMenuOpen = false">
								Spalte links einfügen
							</button>
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="editor?.chain().focus().addColumnAfter().run(); tableMenuOpen = false">
								Spalte rechts einfügen
							</button>
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="editor?.chain().focus().deleteColumn().run(); tableMenuOpen = false">
								Spalte löschen
							</button>
							<div class="dropdown-divider" />
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="editor?.chain().focus().addRowBefore().run(); tableMenuOpen = false">
								Zeile oben einfügen
							</button>
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="editor?.chain().focus().addRowAfter().run(); tableMenuOpen = false">
								Zeile unten einfügen
							</button>
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="editor?.chain().focus().deleteRow().run(); tableMenuOpen = false">
								Zeile löschen
							</button>
							<div class="dropdown-divider" />
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="editor?.chain().focus().toggleHeaderRow().run(); tableMenuOpen = false">
								Kopfzeile umschalten
							</button>
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="editor?.chain().focus().mergeCells().run(); tableMenuOpen = false">
								Zellen verbinden
							</button>
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="editor?.chain().focus().splitCell().run(); tableMenuOpen = false">
								Zelle teilen
							</button>
							<div class="dropdown-divider" />
							<button type="button"
								class="dropdown-item dropdown-item-danger"
								@mousedown.prevent
								@click="editor?.chain().focus().deleteTable().run(); tableMenuOpen = false">
								Tabelle löschen
							</button>
						</template>
					</div>
				</div>
			</div>
			<EditorContent
				:editor="editor"
				class="protocol-input"
				@contextmenu="onEditorContextMenu" />
			<input
				ref="fileInput"
				type="file"
				accept="image/*"
				class="image-file-input"
				@change="onImagePicked">

			<!-- Right-click context menu for table operations (teleported to
			     body so it is not clipped by overflow containers) -->
			<Teleport to="body">
				<div
					v-if="contextMenuVisible"
					class="table-context-menu"
					:style="{ left: contextMenuX + 'px', top: contextMenuY + 'px' }">
					<button type="button"
						class="dropdown-item"
						@mousedown.prevent
						@click="editor?.chain().focus().addColumnBefore().run(); contextMenuVisible = false">
						Spalte links einfügen
					</button>
					<button type="button"
						class="dropdown-item"
						@mousedown.prevent
						@click="editor?.chain().focus().addColumnAfter().run(); contextMenuVisible = false">
						Spalte rechts einfügen
					</button>
					<button type="button"
						class="dropdown-item"
						@mousedown.prevent
						@click="editor?.chain().focus().deleteColumn().run(); contextMenuVisible = false">
						Spalte löschen
					</button>
					<div class="dropdown-divider" />
					<button type="button"
						class="dropdown-item"
						@mousedown.prevent
						@click="editor?.chain().focus().addRowBefore().run(); contextMenuVisible = false">
						Zeile oben einfügen
					</button>
					<button type="button"
						class="dropdown-item"
						@mousedown.prevent
						@click="editor?.chain().focus().addRowAfter().run(); contextMenuVisible = false">
						Zeile unten einfügen
					</button>
					<button type="button"
						class="dropdown-item"
						@mousedown.prevent
						@click="editor?.chain().focus().deleteRow().run(); contextMenuVisible = false">
						Zeile löschen
					</button>
					<div class="dropdown-divider" />
					<button type="button"
						class="dropdown-item"
						@mousedown.prevent
						@click="editor?.chain().focus().toggleHeaderRow().run(); contextMenuVisible = false">
						Kopfzeile umschalten
					</button>
					<button type="button"
						class="dropdown-item"
						@mousedown.prevent
						@click="editor?.chain().focus().mergeCells().run(); contextMenuVisible = false">
						Zellen verbinden
					</button>
					<button type="button"
						class="dropdown-item"
						@mousedown.prevent
						@click="editor?.chain().focus().splitCell().run(); contextMenuVisible = false">
						Zelle teilen
					</button>
					<div class="dropdown-divider" />
					<button type="button"
						class="dropdown-item dropdown-item-danger"
						@mousedown.prevent
						@click="editor?.chain().focus().deleteTable().run(); contextMenuVisible = false">
						Tabelle löschen
					</button>
				</div>
			</Teleport>
		</template>
		<!-- eslint-disable-next-line vue/no-v-html -- the backend sanitizes stored HTML against a tag/attribute whitelist -->
		<div v-else class="protocol-input protocol-readonly" v-html="modelValue" />
	</div>
</template>

<style scoped>
.protocol-editor {
	width: 100%;
}

.editor-toolbar {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
	margin-bottom: 4px;
}

.toolbar-btn {
	/* reset Nextcloud core server.css global button width/min-height */
	width: auto;
	min-height: 0;
	padding: 4px 10px;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large);
	background: var(--color-main-background);
	color: var(--color-main-text);
	font-size: 14px;
	cursor: pointer;
}

.toolbar-btn:hover {
	background: var(--color-background-hover);
}

.toolbar-btn.is-active {
	background: var(--color-primary);
	border-color: var(--color-primary);
	color: var(--color-primary-text);
}

.toolbar-btn:disabled {
	opacity: 0.6;
	cursor: default;
}

/* Dropdown menu for table operations */
.toolbar-dropdown {
	position: relative;
	display: inline-block;
}

.toolbar-dropdown-menu {
	position: absolute;
	top: 100%;
	left: 0;
	z-index: 1000;
	min-width: 200px;
	margin-top: 2px;
	padding: 4px 0;
	background: var(--color-main-background);
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large);
	box-shadow: 0 2px 8px rgba(0, 0, 0, 0.15);
}

.dropdown-item {
	display: block;
	width: 100%;
	padding: 6px 12px;
	border: none;
	background: transparent;
	color: var(--color-main-text);
	font-size: 13px;
	text-align: left;
	cursor: pointer;
}

.dropdown-item:hover {
	background: var(--color-background-hover);
}

.dropdown-item-danger {
	color: var(--color-error);
}

.dropdown-item-danger:hover {
	background: var(--color-error);
	color: var(--color-primary-text);
}

.dropdown-divider {
	height: 1px;
	margin: 4px 0;
	background: var(--color-border);
}

.image-file-input {
	display: none;
}

/* bordered box around the TipTap editing surface */
.protocol-input {
	box-sizing: border-box;
	width: 100%;
	max-width: 100%;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large);
	background: var(--color-main-background);
	color: var(--color-main-text);
	font-size: 14px;
	line-height: 1.5;
}

.protocol-input:focus-within {
	border-color: var(--color-primary);
}

/* the actual editing surface rendered by TipTap; width/border/background
   must be reset explicitly: Nextcloud core styles every
   div[contenteditable] globally with width:130px and a 2px border */
.protocol-input :deep(.tiptap) {
	box-sizing: border-box;
	width: 100%;
	max-width: 100%;
	min-height: 9em;
	padding: 10px 12px;
	border: none;
	border-radius: 0;
	background: transparent;
	outline: none;
}

.protocol-input :deep(img) {
	max-width: 100%;
	height: auto;
}

.protocol-input :deep(blockquote) {
	margin: 0.5em 0;
	padding-left: 12px;
	border-left: 3px solid var(--color-border-dark);
	color: var(--color-text-maxcontrast);
}

.protocol-input :deep(pre) {
	background: var(--color-background-dark);
	padding: 8px 10px;
	border-radius: var(--border-radius-large);
	overflow-x: auto;
}

.protocol-readonly {
	padding: 10px 12px;
	min-height: 9em;
	background: var(--color-background-dark);
}

/* Nextcloud core CSS neutralizes rich text formatting globally
   (reset with font-size:100%/font-weight:inherit on h1-h6,
   em{font-style:normal;color:maxcontrast},
   a{color:main-text;text-decoration:none}), so it is restored
   here for both the editing surface and the read-only view.
   Heading sizes mirror the PDF: toolbar H1 produces h2, H2
   produces h3 and H3 produces h4 at 2pt less than h3; a legacy
   h1 is shown like an h2. */
.protocol-input :deep(em),
.protocol-input :deep(i) {
	font-style: italic;
	color: inherit;
}

.protocol-input :deep(a) {
	color: #00c;
	text-decoration: underline;
}

.protocol-input :deep(h1),
.protocol-input :deep(h2) {
	font-size: 1.5em;
	font-weight: bold;
	margin: 0.5em 0;
}

.protocol-input :deep(h3) {
	font-size: 1.17em;
	font-weight: bold;
	margin: 0.5em 0;
}

.protocol-input :deep(h4) {
	font-size: calc(1.17em - 2pt);
	font-weight: bold;
	margin: 0.5em 0;
}

.protocol-readonly :deep(p) {
	margin: 0.25em 0;
}

/* Nextcloud core CSS breaks list rendering (reset with margin/padding:0
   on ul/ol/li pushes the markers outside the box; ul{list-style:none}
   removes bullets entirely) — restore standard list rendering for both
   the editing surface and the read-only view, mirroring the PDF output:
   markers inside the box, item text indented. */
.protocol-input :deep(ul),
.protocol-input :deep(ol) {
	margin: 0.25em 0;
	padding-left: 24px;
}

.protocol-input :deep(ul) {
	list-style-type: disc;
}

.protocol-input :deep(ol) {
	list-style-type: decimal;
}

.protocol-readonly :deep(blockquote) {
	margin: 0.5em 0;
	padding-left: 12px;
	border-left: 3px solid var(--color-border-dark);
	color: var(--color-text-maxcontrast);
}

.protocol-readonly :deep(pre) {
	background: var(--color-background-hover);
	padding: 8px 10px;
	border-radius: var(--border-radius-large);
	overflow-x: auto;
}

.protocol-readonly :deep(img) {
	max-width: 100%;
	height: auto;
}

/* Table styles for both editing surface and read-only view.
   Nextcloud core CSS resets table borders and padding, so they are
   restored here. Mirrors the PDF output: collapsed borders, header
   row with background, cell padding. */
.protocol-input :deep(table),
.protocol-readonly :deep(table) {
	border-collapse: collapse;
	width: 100%;
	margin: 0.5em 0;
	table-layout: fixed;
}

.protocol-input :deep(th),
.protocol-input :deep(td),
.protocol-readonly :deep(th),
.protocol-readonly :deep(td) {
	border: 1px solid var(--color-border-dark);
	padding: 6px 10px;
	vertical-align: top;
	text-align: left;
	position: relative;
}

.protocol-input :deep(th),
.protocol-readonly :deep(th) {
	background: var(--color-background-dark);
	font-weight: bold;
}

.protocol-input :deep(tr:nth-child(even) td),
.protocol-readonly :deep(tr:nth-child(even) td) {
	background: var(--color-background-hover);
}

/* TipTap adds a selectedCell class on cell selection */
.protocol-input :deep(.selectedCell) {
	background: var(--color-primary-light);
}
</style>

<!-- Non-scoped styles for the teleported context menu (scoped styles do
     not reach content teleported to body) -->
<style>
.table-context-menu {
	position: fixed;
	z-index: 10000;
	min-width: 200px;
	padding: 4px 0;
	background: var(--color-main-background);
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large);
	box-shadow: 0 2px 8px rgba(0, 0, 0, 0.15);
}
</style>
