<script setup lang="ts">
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { EditorContent, useEditor } from '@tiptap/vue-3'
import StarterKit from '@tiptap/starter-kit'
import Image from '@tiptap/extension-image'
import { Table, TableRow, TableCell, TableHeader } from '@tiptap/extension-table'
import { TextStyle, Color, BackgroundColor } from '@tiptap/extension-text-style'
import { errorMessage } from '../api'

// Images use a custom mouse-based drag (see imageDrag below) instead of
// ProseMirror's native HTML5 node dragging, which is unreliable in this
// environment. Setting draggable: false prevents the browser from starting
// a native image drag that ProseMirror would not handle.
const CustomImage = Image.extend({
	draggable: false,
})

const props = defineProps<{
	/** HTML content of the protocol entry */
	modelValue: string
	/** false renders the read-only view instead of the editor */
	editable: boolean
	/**
	 * Uploads an image file and returns its serving URL. Provided by the
	 * parent, which knows what the edited content belongs to (protocol
	 * entry, agenda item details, ...). Optional: without it the image
	 * toolbar button is hidden and drop/paste of images is ignored.
	 */
	uploadImage?(file: File): Promise<{ id: number, url: string }>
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
		CustomImage,
		TextStyle,
		Color,
		BackgroundColor,
		Table.configure({
			resizable: true,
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
// Currently active text color ('' = default/inherit)
const currentColor = ref('')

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
	active.paragraph = e.isActive('paragraph')
	currentColor.value = (e.getAttributes('textStyle').color as string | undefined) ?? ''
	active.highlight = !!e.getAttributes('textStyle').backgroundColor
}

// Tracks whether a native HTML5 drag (e.g. dragging a text selection)
// originated inside the editor. OS file drags never fire dragstart on the
// editor DOM, so this flag lets our file-drop handler distinguish internal
// content drags from OS file drops.
const isInternalDrag = ref(false)

// Custom mouse-based image dragging. ProseMirror's native HTML5 node drag
// is unreliable here, so images (CustomImage has draggable: false) are
// moved via mouse events and a ProseMirror transaction instead.
interface ImageDragState {
	pos: number
	src: string
	startX: number
	startY: number
	active: boolean
	currentX: number
	currentY: number
}

const imageDrag = ref<ImageDragState | null>(null)

// Screen coordinates of the drop indicator line shown while dragging an
// image, mirroring ProseMirror's dropcursor for native drags.
const dropIndicator = ref<{ left: number, top: number, height: number } | null>(null)

/**
 * Computes the drop indicator line position for the given mouse
 * coordinates. Returns null when the cursor is outside the editor or
 * over the image being dragged.
 *
 * @param {number} clientX - mouse X in viewport coordinates
 * @param {number} clientY - mouse Y in viewport coordinates
 * @param {number} dragFrom - document position of the dragged image
 * @param {number} dragTo - end position of the dragged image
 * @return {{ left: number, top: number, height: number } | null} indicator geometry
 */
function computeDropIndicator(clientX: number, clientY: number, dragFrom: number, dragTo: number): { left: number, top: number, height: number } | null {
	const view = editor.value?.view
	if (!view) {
		return null
	}
	const drop = view.posAtCoords({ left: clientX, top: clientY })
	if (!drop || (drop.pos >= dragFrom && drop.pos <= dragTo)) {
		return null
	}
	const coords = view.coordsAtPos(drop.pos, 1)
	return {
		left: coords.left,
		top: coords.top,
		height: Math.max(coords.bottom - coords.top, 24),
	}
}

/**
 * Finds the document position of the image node whose DOM contains the given element.
 *
 * @param {HTMLElement} el - the element (e.g. the <img>) to locate
 * @return {number | null} the document position, or null when not found
 */
function findImagePos(el: HTMLElement): number | null {
	const view = editor.value?.view
	if (!view) {
		return null
	}
	let result: number | null = null
	view.state.doc.descendants((node, pos) => {
		if (result !== null) {
			return false
		}
		if (node.type.name === 'image') {
			const dom = view.nodeDOM(pos)
			if (dom === el || (dom instanceof HTMLElement && dom.contains(el))) {
				result = pos
				return false
			}
		}
		return true
	})
	return result
}

function onEditorMouseDown(event: MouseEvent) {
	if (event.button !== 0 || !props.editable) {
		return
	}
	const target = event.target as HTMLElement
	if (target.tagName !== 'IMG') {
		return
	}
	const pos = findImagePos(target)
	if (pos === null) {
		return
	}
	imageDrag.value = {
		pos,
		src: (target as HTMLImageElement).src,
		startX: event.clientX,
		startY: event.clientY,
		active: false,
		currentX: event.clientX,
		currentY: event.clientY,
	}
}

function onDocumentMouseMove(event: MouseEvent) {
	const drag = imageDrag.value
	if (!drag) {
		return
	}
	drag.currentX = event.clientX
	drag.currentY = event.clientY
	if (!drag.active) {
		const dx = event.clientX - drag.startX
		const dy = event.clientY - drag.startY
		if (Math.sqrt(dx * dx + dy * dy) < 5) {
			return
		}
		drag.active = true
		// Prevent text selection while dragging
		document.getSelection()?.removeAllRanges()
	}
	// Update the drop indicator line position
	const view = editor.value?.view
	if (view) {
		const node = view.state.doc.nodeAt(drag.pos)
		dropIndicator.value = computeDropIndicator(
			event.clientX,
			event.clientY,
			drag.pos,
			drag.pos + (node?.nodeSize ?? 0),
		)
	}
	// Capture phase: stop ProseMirror from processing mouse events during
	// the drag (it would otherwise update the text selection).
	event.preventDefault()
	event.stopPropagation()
}

function onDocumentMouseUp(event: MouseEvent) {
	const drag = imageDrag.value
	imageDrag.value = null
	dropIndicator.value = null
	if (!drag?.active) {
		return
	}
	// Capture phase: prevent ProseMirror from handling this mouseup.
	event.preventDefault()
	event.stopPropagation()
	const view = editor.value?.view
	if (!view) {
		return
	}
	const drop = view.posAtCoords({ left: event.clientX, top: event.clientY })
	if (!drop) {
		return
	}
	const { state, dispatch } = view
	const node = state.doc.nodeAt(drag.pos)
	if (!node) {
		return
	}
	const from = drag.pos
	const to = from + node.nodeSize
	// Ignore drops inside the image being moved
	if (drop.pos >= from && drop.pos <= to) {
		return
	}
	const tr = state.tr
	tr.delete(from, to)
	// Map the drop position through the deletion step
	const insertPos = tr.mapping.map(drop.pos, -1)
	tr.insert(insertPos, node)
	dispatch(tr)
}

watch(editor, (e) => {
	if (!e) {
		return
	}
	e.on('transaction', refreshActive)
	refreshActive()
	e.view.dom.addEventListener('dragstart', () => {
		isInternalDrag.value = true
	}, true)
	e.view.dom.addEventListener('mousedown', onEditorMouseDown, true)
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

function onDocumentDragEnd() {
	isInternalDrag.value = false
}

onMounted(() => {
	document.addEventListener('click', onDocumentClick)
	document.addEventListener('keydown', onDocumentKeydown)
	document.addEventListener('dragend', onDocumentDragEnd, true)
	document.addEventListener('mousemove', onDocumentMouseMove, true)
	document.addEventListener('mouseup', onDocumentMouseUp, true)
})

onUnmounted(() => {
	document.removeEventListener('click', onDocumentClick)
	document.removeEventListener('keydown', onDocumentKeydown)
	document.removeEventListener('dragend', onDocumentDragEnd, true)
	document.removeEventListener('mousemove', onDocumentMouseMove, true)
	document.removeEventListener('mouseup', onDocumentMouseUp, true)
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
// Which toolbar dropdown is currently open (null = none). Only one dropdown
// can be open at a time.
const openDropdown = ref<string | null>(null)

function toggleDropdown(name: string) {
	openDropdown.value = openDropdown.value === name ? null : name
}

// Right-click context menu state (shown when right-clicking inside a table)
const contextMenuVisible = ref(false)
const contextMenuX = ref(0)
const contextMenuY = ref(0)

function insertTable(rows: number, cols: number) {
	editor.value?.chain().focus().insertTable({ rows, cols, withHeaderRow: true }).run()
}

// Remove all inline marks (bold, italic, ...) and convert block nodes
// (headings, quotes, lists) back to plain paragraphs.
function clearFormatting() {
	editor.value?.chain().focus().unsetAllMarks().clearNodes().run()
}

// Preset text colors offered in the color dropdown; chosen dark enough to
// stay readable on the light editor background.
const textColors: { value: string, label: string }[] = [
	{ value: '#000000', label: 'Schwarz' },
	{ value: '#666666', label: 'Grau' },
	{ value: '#cc0000', label: 'Rot' },
	{ value: '#e65100', label: 'Orange' },
	{ value: '#2e7d32', label: 'Grün' },
	{ value: '#1565c0', label: 'Blau' },
	{ value: '#6a1b9a', label: 'Lila' },
	{ value: '#00838f', label: 'Türkis' },
]

function setTextColor(color: string) {
	// Clicking the already-active swatch removes the color again; the
	// dropdown has no separate "default color" entry.
	if (currentColor.value === color) {
		editor.value?.chain().focus().unsetColor().run()
	} else {
		editor.value?.chain().focus().setColor(color).run()
	}
	openDropdown.value = null
}

// Text highlight is a simple toggle with a single fixed color (bright
// yellow), no dropdown.
const HIGHLIGHT_COLOR = '#ffff00'

function toggleHighlight() {
	const e = editor.value
	if (!e) {
		return
	}
	if (e.getAttributes('textStyle').backgroundColor) {
		e.chain().focus().unsetBackgroundColor().run()
	} else {
		e.chain().focus().setBackgroundColor(HIGHLIGHT_COLOR).run()
	}
}

// Material Design Icon paths (24x24 viewBox) for the toolbar buttons.
const icons: Record<string, string> = {
	bold: 'M15.6 10.79c.97-.67 1.65-1.77 1.65-2.79 0-2.26-1.75-4-4-4H7v14h7.04c2.09 0 3.71-1.7 3.71-3.79 0-1.52-.86-2.82-2.15-3.42zM10 6.5h3c.83 0 1.5.67 1.5 1.5s-.67 1.5-1.5 1.5h-3v-3zm3.5 9H10v-3h3.5c.83 0 1.5.67 1.5 1.5s-.67 1.5-1.5 1.5z',
	italic: 'M10 4v3h2.21l-3.42 8H6v3h8v-3h-2.21l3.42-8H18V4z',
	underline: 'M12 17c3.31 0 6-2.69 6-6V3h-2.5v8c0 1.93-1.57 3.5-3.5 3.5S8.5 12.93 8.5 11V3H6v8c0 3.31 2.69 6 6 6zm-7 2v2h14v-2H5z',
	strike: 'M10 19h4v-3h-4v3zM5 4v3h5v3h4V7h5V4H5zM3 14h18v-2H3v2z',
	styles: 'M9 4v3h5v12h3V7h5V4H9zm-6 8h3v7h3v-7h3V9H3v3z',
	bulletList: 'M4 10.5c-.83 0-1.5.67-1.5 1.5s.67 1.5 1.5 1.5 1.5-.67 1.5-1.5-.67-1.5-1.5-1.5zm0-6c-.83 0-1.5.67-1.5 1.5S3.17 7.5 4 7.5 5.5 6.83 5.5 6 4.83 4.5 4 4.5zm0 12c-.83 0-1.5.67-1.5 1.5s.67 1.5 1.5 1.5 1.5-.67 1.5-1.5-.67-1.5-1.5-1.5zM7 19h14v-2H7v2zm0-6h14v-2H7v2zm0-8v2h14V5H7z',
	orderedList: 'M2 17h2v.5H3v1h1v.5H2v1h3v-4H2v1zm1-9h1V4H2v1h1v3zm-1 3h1.8L2 13.1v.9h3v-1H3.2L5 10.9V10H2v1zm5-6v2h14V5H7zm0 14h14v-2H7v2zm0-6h14v-2H7v2z',
	quote: 'M6 17h3l2-4V7H5v6h3zm8 0h3l2-4V7h-6v6h3z',
	code: 'M9.4 16.6L4.8 12l4.6-4.6L8 6l-6 6 6 6 1.4-1.4zm5.2 0l4.6-4.6-4.6-4.6L16 6l6 6-6 6-1.4-1.4z',
	link: 'M3.9 12c0-1.71 1.39-3.1 3.1-3.1h4V7H7c-2.76 0-5 2.24-5 5s2.24 5 5 5h4v-1.9H7c-1.71 0-3.1-1.39-3.1-3.1zM8 13h8v-2H8v2zm9-6h-4v1.9h4c1.71 0 3.1 1.39 3.1 3.1s-1.39 3.1-3.1 3.1h-4V17h4c2.76 0 5-2.24 5-5s-2.24-5-5-5z',
	image: 'M21 19V5c0-1.1-.9-2-2-2H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2zM8.5 13.5l2.5 3.01L14.5 12l4.5 6H5l3.5-4.5z',
	table: 'M20 3H4c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm0 2v3H4V5h16zM4 19v-6h4v6H4zm6 0v-6h4v6h-4zm6 0v-6h4v6h-4z',
	clear: 'M3.27 5L2 6.27l6.97 6.97L6.5 19h3l1.57-3.66L16.73 21 18 19.73 3.27 5zM6 5v.18L8.82 8h1.79l-.92 2.06c.67.24 1.24.67 1.62 1.21L13.17 8H21v2h-3.16l-2.54 2.54L17.5 15c.59-.59.58-1.54-.02-2.12L13.5 9H15V7h-2.5l-1.84-1.84L6 5z',
	chevronDown: 'M7.41 8.59L12 13.17l4.59-4.58L18 10l-6 6-6-6 1.41-1.41z',
}

// Close dropdowns when clicking outside
function onDocumentClick(event: MouseEvent) {
	const target = event.target as HTMLElement
	if (!target.closest('.toolbar-dropdown')) {
		openDropdown.value = null
	}
	if (!target.closest('.table-context-menu')) {
		contextMenuVisible.value = false
	}
}

function onDocumentKeydown(event: KeyboardEvent) {
	if (event.key === 'Escape') {
		contextMenuVisible.value = false
		openDropdown.value = null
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
	if (!file) {
		return
	}
	await uploadImages([file])
}

/**
 * Extracts image files from a DataTransfer (drop or paste event).
 * Returns an empty array when no image files are present.
 *
 * Uses `files` first (populated during drop), then falls back to
 * `items` (also accessible during dragover on some browsers).
 *
 * @param {DataTransfer | null} dataTransfer - the DataTransfer from a drop or paste event
 * @return {File[]} array of image files found in the data transfer
 */
function imageFilesFromDataTransfer(dataTransfer: DataTransfer | null): File[] {
	if (!dataTransfer) {
		return []
	}
	// Preferred: direct file list (populated during drop and paste)
	if (dataTransfer.files.length > 0) {
		return Array.from(dataTransfer.files).filter((file) => file.type.startsWith('image/'))
	}
	// Fallback: DataTransferItemList (accessible in more event phases)
	const files: File[] = []
	for (const item of Array.from(dataTransfer.items)) {
		if (item.kind === 'file' && item.type.startsWith('image/')) {
			const file = item.getAsFile()
			if (file) {
				files.push(file)
			}
		}
	}
	return files
}

/**
 * Uploads image files via the parent-provided uploadImage callback and
 * inserts them into the editor. When `pos` is given (drop), images are
 * inserted at that document position; otherwise at the current cursor
 * selection.
 *
 * @param {File[]} files - the image files to upload
 * @param {number} [pos] - optional document position for insertion (used for drops)
 */
async function uploadImages(files: File[], pos?: number) {
	if (!props.uploadImage || files.length === 0) {
		return
	}
	uploading.value = true
	try {
		for (const file of files) {
			const image = await props.uploadImage(file)
			const e = editor.value
			if (!e) {
				continue
			}
			if (pos !== undefined) {
				e.chain().focus().setTextSelection(pos).setImage({ src: image.url }).run()
			} else {
				e.chain().focus().setImage({ src: image.url }).run()
			}
		}
	} catch (e) {
		emit('error', errorMessage(e))
	} finally {
		uploading.value = false
	}
}

// Drag-over state for the drop overlay. A counter is used because
// dragenter/dragleave fire for every element boundary crossed inside
// the editor; the overlay is only hidden when the counter reaches zero.
const dragDepth = ref(0)
const dragActive = computed(() => dragDepth.value > 0 && !!props.uploadImage)

function hasImageFiles(dataTransfer: DataTransfer | null): boolean {
	// Internal node drags (moving an existing image) must not be treated
	// as file drops — the browser includes "Files" in dataTransfer.types
	// for native image drags because the <img> has a src URL.
	if (isInternalDrag.value) {
		return false
	}
	if (!dataTransfer) {
		return false
	}
	return Array.from(dataTransfer.types).includes('Files')
}

function onDragEnter(event: DragEvent) {
	if (!props.uploadImage || !hasImageFiles(event.dataTransfer)) {
		return
	}
	event.preventDefault()
	dragDepth.value++
}

function onDragOver(event: DragEvent) {
	if (!props.uploadImage || !hasImageFiles(event.dataTransfer)) {
		return
	}
	// required to allow the drop
	event.preventDefault()
	if (event.dataTransfer) {
		event.dataTransfer.dropEffect = 'copy'
	}
}

function onDragLeave() {
	dragDepth.value = Math.max(0, dragDepth.value - 1)
}

// Capture-phase drop handler on the wrapper div. The .capture modifier
// ensures this runs BEFORE ProseMirror's own drop handling, so we can
// intercept image file drops and stop ProseMirror from processing them
// (which would show its drop cursor but fail to insert OS files).
function onDropCapture(event: DragEvent) {
	dragDepth.value = 0
	// Internal node drags (moving an existing image within the editor)
	// must be handled by ProseMirror, not by our file upload handler.
	if (isInternalDrag.value) {
		return
	}
	const files = imageFilesFromDataTransfer(event.dataTransfer)
	if (files.length === 0 || !props.uploadImage) {
		return
	}
	event.preventDefault()
	event.stopPropagation()
	const pos = editor.value?.view.posAtCoords({ left: event.clientX, top: event.clientY })
	uploadImages(files, pos?.pos)
}

// Capture-phase paste handler on the wrapper div. When the clipboard
// contains image files (e.g. screenshots), upload and insert them at
// the cursor instead of letting ProseMirror paste them as base64.
function onPasteCapture(event: ClipboardEvent) {
	const files = imageFilesFromDataTransfer(event.clipboardData)
	if (files.length === 0 || !props.uploadImage) {
		return
	}
	event.preventDefault()
	event.stopPropagation()
	uploadImages(files)
}
</script>

<template>
	<div class="protocol-editor" :class="{ 'protocol-editor-editable': editable }">
		<template v-if="editable">
			<div class="editor-toolbar">
				<!-- Inline formatting -->
				<button
					type="button"
					class="toolbar-btn"
					:class="{ 'is-active': active.bold }"
					title="Fett"
					@mousedown.prevent
					@click="editor?.chain().focus().toggleBold().run()">
					<svg width="16"
						height="16"
						viewBox="0 0 24 24"
						fill="currentColor"
						aria-hidden="true"><path :d="icons.bold" /></svg>
				</button>
				<button
					type="button"
					class="toolbar-btn"
					:class="{ 'is-active': active.italic }"
					title="Kursiv"
					@mousedown.prevent
					@click="editor?.chain().focus().toggleItalic().run()">
					<svg width="16"
						height="16"
						viewBox="0 0 24 24"
						fill="currentColor"
						aria-hidden="true"><path :d="icons.italic" /></svg>
				</button>
				<button
					type="button"
					class="toolbar-btn"
					:class="{ 'is-active': active.underline }"
					title="Unterstrichen"
					@mousedown.prevent
					@click="editor?.chain().focus().toggleUnderline().run()">
					<svg width="16"
						height="16"
						viewBox="0 0 24 24"
						fill="currentColor"
						aria-hidden="true"><path :d="icons.underline" /></svg>
				</button>
				<button
					type="button"
					class="toolbar-btn"
					:class="{ 'is-active': active.strike }"
					title="Durchgestrichen"
					@mousedown.prevent
					@click="editor?.chain().focus().toggleStrike().run()">
					<svg width="16"
						height="16"
						viewBox="0 0 24 24"
						fill="currentColor"
						aria-hidden="true"><path :d="icons.strike" /></svg>
				</button>
				<!-- Text color dropdown -->
				<div class="toolbar-dropdown">
					<button
						type="button"
						class="toolbar-btn toolbar-color-btn"
						:class="{ 'is-active': currentColor !== '' }"
						title="Textfarbe"
						@mousedown.prevent
						@click="toggleDropdown('color')">
						<span class="color-btn-inner">
							<span class="color-btn-letter" :style="{ color: currentColor || undefined }">A</span>
							<span class="color-btn-bar" :style="{ background: currentColor || 'var(--color-main-text)' }" />
						</span>
						<svg class="chevron"
							width="12"
							height="12"
							viewBox="0 0 24 24"
							fill="currentColor"
							aria-hidden="true"><path :d="icons.chevronDown" /></svg>
					</button>
					<div v-if="openDropdown === 'color'" class="toolbar-dropdown-menu color-dropdown-menu">
						<div class="color-swatches">
							<button v-for="c in textColors"
								:key="c.value"
								type="button"
								class="color-swatch"
								:class="{ 'is-active': currentColor === c.value }"
								:title="c.label"
								:style="{ background: c.value }"
								@mousedown.prevent
								@click="setTextColor(c.value)" />
						</div>
					</div>
				</div>
				<!-- Text highlight toggle (fixed bright yellow) -->
				<button
					type="button"
					class="toolbar-btn"
					:class="{ 'is-active': active.highlight }"
					title="Text markieren (gelb)"
					@mousedown.prevent
					@click="toggleHighlight">
					<span class="highlight-btn-letter">A</span>
				</button>
				<div class="toolbar-separator" />
				<!-- Lists dropdown -->
				<div class="toolbar-dropdown">
					<button
						type="button"
						class="toolbar-btn"
						:class="{ 'is-active': active.bulletList || active.orderedList }"
						title="Listen"
						@mousedown.prevent
						@click="toggleDropdown('lists')">
						<svg width="16"
							height="16"
							viewBox="0 0 24 24"
							fill="currentColor"
							aria-hidden="true"><path :d="icons.bulletList" /></svg>
						<svg class="chevron"
							width="12"
							height="12"
							viewBox="0 0 24 24"
							fill="currentColor"
							aria-hidden="true"><path :d="icons.chevronDown" /></svg>
					</button>
					<div v-if="openDropdown === 'lists'" class="toolbar-dropdown-menu">
						<button type="button"
							class="dropdown-item"
							:class="{ 'is-active': active.bulletList }"
							@mousedown.prevent
							@click="editor?.chain().focus().toggleBulletList().run(); openDropdown = null">
							<svg width="14"
								height="14"
								viewBox="0 0 24 24"
								fill="currentColor"
								aria-hidden="true"><path :d="icons.bulletList" /></svg>
							Aufzählung
						</button>
						<button type="button"
							class="dropdown-item"
							:class="{ 'is-active': active.orderedList }"
							@mousedown.prevent
							@click="editor?.chain().focus().toggleOrderedList().run(); openDropdown = null">
							<svg width="14"
								height="14"
								viewBox="0 0 24 24"
								fill="currentColor"
								aria-hidden="true"><path :d="icons.orderedList" /></svg>
							Nummerierte Liste
						</button>
					</div>
				</div>
				<div class="toolbar-separator" />
				<!-- Text styles dropdown (headings, quote, code) -->
				<div class="toolbar-dropdown">
					<button
						type="button"
						class="toolbar-btn"
						:class="{ 'is-active': active.heading1 || active.heading2 || active.heading3 || active.blockquote || active.code }"
						title="Text Stile"
						@mousedown.prevent
						@click="toggleDropdown('styles')">
						<svg width="16"
							height="16"
							viewBox="0 0 24 24"
							fill="currentColor"
							aria-hidden="true"><path :d="icons.styles" /></svg>
						<svg class="chevron"
							width="12"
							height="12"
							viewBox="0 0 24 24"
							fill="currentColor"
							aria-hidden="true"><path :d="icons.chevronDown" /></svg>
					</button>
					<div v-if="openDropdown === 'styles'" class="toolbar-dropdown-menu">
						<button type="button"
							class="dropdown-item"
							:class="{ 'is-active': active.paragraph }"
							@mousedown.prevent
							@click="editor?.chain().focus().setParagraph().run(); openDropdown = null">
							Normaler Text
						</button>
						<button type="button"
							class="dropdown-item dropdown-heading-1"
							:class="{ 'is-active': active.heading1 }"
							@mousedown.prevent
							@click="editor?.chain().focus().toggleHeading({ level: 2 }).run(); openDropdown = null">
							Überschrift 1
						</button>
						<button type="button"
							class="dropdown-item dropdown-heading-2"
							:class="{ 'is-active': active.heading2 }"
							@mousedown.prevent
							@click="editor?.chain().focus().toggleHeading({ level: 3 }).run(); openDropdown = null">
							Überschrift 2
						</button>
						<button type="button"
							class="dropdown-item dropdown-heading-3"
							:class="{ 'is-active': active.heading3 }"
							@mousedown.prevent
							@click="editor?.chain().focus().toggleHeading({ level: 4 }).run(); openDropdown = null">
							Überschrift 3
						</button>
						<div class="dropdown-divider" />
						<button type="button"
							class="dropdown-item dropdown-quote"
							:class="{ 'is-active': active.blockquote }"
							@mousedown.prevent
							@click="editor?.chain().focus().toggleBlockquote().run(); openDropdown = null">
							Zitat
						</button>
						<button type="button"
							class="dropdown-item dropdown-code"
							:class="{ 'is-active': active.code }"
							@mousedown.prevent
							@click="editor?.chain().focus().toggleCode().run(); openDropdown = null">
							Code
						</button>
					</div>
				</div>
				<div class="toolbar-separator" />
				<!-- Insert: link, image -->
				<button
					type="button"
					class="toolbar-btn"
					:class="{ 'is-active': active.link }"
					title="Link"
					@mousedown.prevent
					@click="toggleLink">
					<svg width="16"
						height="16"
						viewBox="0 0 24 24"
						fill="currentColor"
						aria-hidden="true"><path :d="icons.link" /></svg>
				</button>
				<button
					v-if="uploadImage"
					type="button"
					class="toolbar-btn"
					title="Bild einfügen"
					:disabled="uploading"
					@mousedown.prevent
					@click="pickImage">
					<svg width="16"
						height="16"
						viewBox="0 0 24 24"
						fill="currentColor"
						aria-hidden="true"><path :d="icons.image" /></svg>
				</button>
				<!-- Table dropdown -->
				<div class="toolbar-dropdown">
					<button
						type="button"
						class="toolbar-btn"
						:class="{ 'is-active': active.table }"
						title="Tabelle"
						@mousedown.prevent
						@click="toggleDropdown('table')">
						<svg width="16"
							height="16"
							viewBox="0 0 24 24"
							fill="currentColor"
							aria-hidden="true"><path :d="icons.table" /></svg>
						<svg class="chevron"
							width="12"
							height="12"
							viewBox="0 0 24 24"
							fill="currentColor"
							aria-hidden="true"><path :d="icons.chevronDown" /></svg>
					</button>
					<div v-if="openDropdown === 'table'" class="toolbar-dropdown-menu">
						<template v-if="!active.table">
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="insertTable(3, 3); openDropdown = null">
								Tabelle einfügen (3×3)
							</button>
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="insertTable(2, 2); openDropdown = null">
								Tabelle einfügen (2×2)
							</button>
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="insertTable(4, 2); openDropdown = null">
								Tabelle einfügen (4×2)
							</button>
						</template>
						<template v-else>
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="editor?.chain().focus().addColumnBefore().run(); openDropdown = null">
								Spalte links einfügen
							</button>
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="editor?.chain().focus().addColumnAfter().run(); openDropdown = null">
								Spalte rechts einfügen
							</button>
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="editor?.chain().focus().deleteColumn().run(); openDropdown = null">
								Spalte löschen
							</button>
							<div class="dropdown-divider" />
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="editor?.chain().focus().addRowBefore().run(); openDropdown = null">
								Zeile oben einfügen
							</button>
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="editor?.chain().focus().addRowAfter().run(); openDropdown = null">
								Zeile unten einfügen
							</button>
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="editor?.chain().focus().deleteRow().run(); openDropdown = null">
								Zeile löschen
							</button>
							<div class="dropdown-divider" />
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="editor?.chain().focus().toggleHeaderRow().run(); openDropdown = null">
								Kopfzeile umschalten
							</button>
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="editor?.chain().focus().mergeCells().run(); openDropdown = null">
								Zellen verbinden
							</button>
							<button type="button"
								class="dropdown-item"
								@mousedown.prevent
								@click="editor?.chain().focus().splitCell().run(); openDropdown = null">
								Zelle teilen
							</button>
							<div class="dropdown-divider" />
							<button type="button"
								class="dropdown-item dropdown-item-danger"
								@mousedown.prevent
								@click="editor?.chain().focus().deleteTable().run(); openDropdown = null">
								Tabelle löschen
							</button>
						</template>
					</div>
				</div>
				<div class="toolbar-separator" />
				<!-- Clear formatting -->
				<button
					type="button"
					class="toolbar-btn"
					title="Formatierung entfernen"
					@mousedown.prevent
					@click="clearFormatting">
					<svg width="16"
						height="16"
						viewBox="0 0 24 24"
						fill="currentColor"
						aria-hidden="true"><path :d="icons.clear" /></svg>
				</button>
			</div>
			<div
				class="editor-drop-zone"
				@dragenter="onDragEnter"
				@dragover="onDragOver"
				@dragleave="onDragLeave"
				@drop.capture="onDropCapture"
				@paste.capture="onPasteCapture">
				<EditorContent
					:editor="editor"
					class="protocol-input"
					@contextmenu="onEditorContextMenu" />
				<!-- Drop overlay shown while dragging image files over the editor -->
				<div v-if="dragActive" class="drop-overlay">
					<div class="drop-overlay-content">
						{{ uploading ? 'Bild wird hochgeladen …' : 'Bild hier ablegen' }}
					</div>
				</div>
			</div>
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

			<!-- Floating image clone shown while custom-dragging an image -->
			<Teleport to="body">
				<img
					v-if="imageDrag?.active"
					:src="imageDrag.src"
					class="image-drag-ghost"
					:style="{ left: imageDrag.currentX + 'px', top: imageDrag.currentY + 'px' }"
					alt=""
					draggable="false">
				<!-- Drop indicator line, mirroring ProseMirror's dropcursor -->
				<div
					v-if="dropIndicator"
					class="image-drop-indicator"
					:style="{
						left: dropIndicator.left + 'px',
						top: dropIndicator.top + 'px',
						height: dropIndicator.height + 'px',
					}" />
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

/* One bordered box around toolbar and editing surface (Freescout-style).
   The border deliberately does NOT change on focus. */
.protocol-editor-editable {
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large);
	background: var(--color-main-background);
}

.editor-toolbar {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
	padding: 4px 6px;
	background: var(--color-background-dark);
	border-bottom: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large) var(--border-radius-large) 0 0;
}

.toolbar-btn {
	/* reset Nextcloud core server.css global button width/min-height */
	width: auto;
	min-height: 0;
	padding: 4px 8px;
	border: 1px solid transparent;
	border-radius: var(--border-radius-large);
	background: transparent;
	color: var(--color-main-text);
	font-size: 14px;
	cursor: pointer;
	display: inline-flex;
	align-items: center;
	gap: 2px;
}

.toolbar-btn:hover {
	background: var(--color-background-hover);
}

.toolbar-btn.is-active {
	/* light gray, visibly darker than the toolbar background
	   (--color-background-dark) */
	background: var(--color-background-darker);
	border-color: transparent;
	color: var(--color-main-text);
}

.toolbar-btn:disabled {
	opacity: 0.6;
	cursor: default;
}

/* Small chevron icon inside dropdown toggle buttons */
.toolbar-btn .chevron {
	opacity: 0.6;
	margin-left: -2px;
}

/* Text color button: "A" with a bar in the current color below it */
.color-btn-inner {
	display: inline-flex;
	flex-direction: column;
	align-items: center;
	line-height: 1;
}

.color-btn-letter {
	font-weight: bold;
	font-size: 14px;
}

.color-btn-bar {
	width: 16px;
	height: 3px;
	margin-top: 2px;
	border-radius: 1px;
}

/* Text highlight button: "A" on a bright yellow background */
.highlight-btn-letter {
	padding: 0 3px;
	background: #ffff00;
	color: #000000;
	font-weight: bold;
	font-size: 14px;
	line-height: 1.2;
	border-radius: 2px;
}

.color-dropdown-menu {
	min-width: 180px;
}

.color-swatches {
	display: grid;
	grid-template-columns: repeat(4, 1fr);
	gap: 6px;
	padding: 6px 12px;
}

.color-swatch {
	width: 24px;
	height: 24px;
	padding: 0;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius);
	cursor: pointer;
}

.color-swatch.is-active {
	outline: 2px solid var(--color-main-text);
	outline-offset: 1px;
}

/* Vertical separator between toolbar button groups */
.toolbar-separator {
	width: 1px;
	align-self: stretch;
	margin: 2px 4px;
	background: var(--color-border-dark);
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
	display: flex;
	align-items: center;
	gap: 8px;
	width: 100%;
	padding: 6px 12px;
	border: none;
	background: transparent;
	color: var(--color-main-text);
	font-size: 13px;
	font-weight: normal;
	text-align: left;
	cursor: pointer;
}

.dropdown-item:hover {
	background: var(--color-background-hover);
}

.dropdown-item.is-active {
	background: var(--color-primary-light);
	color: var(--color-primary);
}

.dropdown-item.is-active:hover {
	background: var(--color-primary-light);
}

.dropdown-item svg {
	flex-shrink: 0;
	opacity: 0.7;
}

/* Heading size previews in the headings dropdown */
.dropdown-heading-1 {
	font-size: 1.5em;
	font-weight: bold;
}

.dropdown-heading-2 {
	font-size: 1.17em;
	font-weight: bold;
}

.dropdown-heading-3 {
	font-size: 1em;
	font-weight: bold;
}

/* Quote and code previews in the styles dropdown */
.dropdown-quote {
	font-style: italic;
	color: var(--color-text-maxcontrast);
	border-left: 3px solid var(--color-border-dark);
	padding-left: 8px;
	margin-left: 4px;
}

.dropdown-code {
	font-family: monospace;
	background: var(--color-background-dark);
	border-radius: 3px;
	padding: 2px 8px;
	margin: 2px 4px;
	width: calc(100% - 8px);
}

.dropdown-item-danger {
	color: var(--sitzungen-error);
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

/* Wrapper around the editing surface that handles drag & drop of image
   files and shows the drop overlay. */
.editor-drop-zone {
	position: relative;
}

.drop-overlay {
	position: absolute;
	inset: 0;
	z-index: 10;
	border: 2px dashed var(--color-primary);
	border-radius: 0 0 var(--border-radius-large) var(--border-radius-large);
	pointer-events: none;
	/* No background fill — the text and ProseMirror's drop cursor must
	   stay visible so the user can see where the image will land. */
}

.drop-overlay-content {
	position: absolute;
	top: 4px;
	left: 50%;
	transform: translateX(-50%);
	padding: 4px 12px;
	background: var(--color-main-background);
	border: 1px solid var(--color-primary);
	border-radius: var(--border-radius-large);
	color: var(--color-primary);
	font-weight: bold;
	font-size: 12px;
	white-space: nowrap;
	box-shadow: 0 1px 4px rgba(0, 0, 0, 0.1);
}

/* bordered box around the TipTap editing surface (readonly variant);
   in the editable variant the outer .protocol-editor-editable provides
   the border instead */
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

.protocol-editor-editable .protocol-input {
	border: none;
	border-radius: 0 0 var(--border-radius-large) var(--border-radius-large);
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

/* Nextcloud core styles div[contenteditable=true]:hover/:focus/:active with
   a border and a box-shadow ring (specificity 0,3,1). Neutralize this with
   higher specificity so the outer box border stays untouched. */
.protocol-editor .protocol-input :deep(.tiptap:hover),
.protocol-editor .protocol-input :deep(.tiptap:focus),
.protocol-editor .protocol-input :deep(.tiptap:active) {
	border: none;
	box-shadow: none;
	outline: none;
}

.protocol-input :deep(img) {
	max-width: 100%;
	height: auto;
	/* Visual affordance for the custom mouse-based image drag.
	   Native HTML5 drag is disabled (CustomImage has draggable: false). */
	cursor: grab;
}

.protocol-input :deep(img:active) {
	cursor: grabbing;
}

/* Visual feedback when an image node is selected in the editor
   (ProseMirror adds this class on node selection). */
.protocol-input :deep(img.ProseMirror-selectednode) {
	outline: 2px solid var(--color-primary);
	outline-offset: 2px;
	border-radius: 2px;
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
	/* Nextcloud core sets table { white-space: nowrap } (inherited by
	   all cells), which suppresses any line wrapping inside cells */
	white-space: normal;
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
	/* long words and URLs must wrap instead of spilling into the
	   next column */
	overflow-wrap: break-word;
	word-break: break-word;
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

/* Column resizing (prosemirror-tables columnResizing plugin): the
   wrapper scrolls horizontally when a resized table is wider than the
   editor; the handle appears at the column border on hover and while
   dragging. */
.protocol-input :deep(.tableWrapper) {
	overflow-x: auto;
}

.protocol-input :deep(.column-resize-handle) {
	position: absolute;
	right: -2px;
	top: 0;
	bottom: -2px;
	width: 4px;
	z-index: 20;
	background-color: var(--color-primary);
	pointer-events: none;
}

.protocol-input :deep(.resize-cursor),
.protocol-input :deep(.resize-cursor *) {
	cursor: col-resize;
}

/* Read-only view: resized columns wider than the box scroll instead of
   breaking the layout (browsers ignore the colwidth attribute, the
   sanitizer emits inline width styles that can exceed the box). */
.protocol-readonly {
	overflow-x: auto;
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

/* Floating image clone that follows the cursor during custom image drag.
   Teleported to body, so styles must be non-scoped. */
.image-drag-ghost {
	position: fixed;
	z-index: 10001;
	max-width: 300px;
	max-height: 200px;
	opacity: 0.7;
	pointer-events: none;
	transform: translate(-50%, -50%);
	border: 2px solid var(--color-primary);
	border-radius: var(--border-radius-large);
	box-shadow: 0 4px 16px rgba(0, 0, 0, 0.25);
}

/* Vertical drop indicator line shown while custom-dragging an image.
   Mirrors the appearance of ProseMirror's dropcursor extension. */
.image-drop-indicator {
	position: fixed;
	z-index: 10001;
	width: 3px;
	background: var(--color-primary);
	pointer-events: none;
	border-radius: 2px;
	transform: translateX(-50%);
}
</style>
