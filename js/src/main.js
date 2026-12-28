import { registerFileAction, DefaultType, FileType, Permission } from '@nextcloud/files'
import { loadState } from '@nextcloud/initial-state'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

const APP_ID = 'safe_html_viewer'
const MAX_PREVIEW_BYTES = 5 * 1024 * 1024 // ViewController::MAX_PREVIEW_BYTES

/**
 * Whether this page is a public share link. Same check as isPublicShare() in
 * @nextcloud/sharing/public, which would add a package to the bundle for two lines.
 */
function isPublicSharePage() {
	return loadState('files_sharing', 'isPublic', null)
		?? document.querySelector('input#isPublic[type="hidden"][name="isPublic"][value="1"]') !== null
}

function isHtmlNode(node) {
	if (!node) return false
	// The preview route serves files only; a folder named "site.html" would open a 403 page.
	if (node.type !== FileType.File) return false
	const name = (node.basename || node.attributes?.name || '').toLowerCase()
	const mime = node.mime || node.attributes?.['mime-type'] || ''
	return name.endsWith('.html') || name.endsWith('.htm')
		|| mime === 'text/html' || mime === 'application/xhtml+xml'
}

// Check the current selection both when offering the action and when opening the tab.
function previewFileId(ctx) {
	// The preview route requires a login and takes exactly one file.
	if (isPublicSharePage()) return null
	const nodes = ctx?.nodes ?? (Array.isArray(ctx) ? ctx : [ctx])
	const node = nodes[0]
	if (nodes.length !== 1 || !isHtmlNode(node)) return null

	// Only rule out known failures here. The controller decides whether a share allows viewing.
	const { permissions, size } = node
	if (typeof permissions === 'number' && (permissions & Permission.READ) === 0) return null
	if (typeof size === 'number' && (size < 0 || size > MAX_PREVIEW_BYTES)) return null

	// Preserve large digit strings, but never open a rounded numeric id.
	const rawId = node.fileid ?? node.attributes?.fileid ?? node.id
	if (typeof rawId === 'number' && !Number.isSafeInteger(rawId)) return null
	const id = String(rawId ?? '')
	return /^0*[1-9]\d*$/.test(id) ? id : null
}

registerFileAction({
	id: 'safe-html-viewer',
	displayName: () => t(APP_ID, 'Safe HTML preview'),
	iconSvgInline: () => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M14 2H6c-1.1 0-2 .9-2 2v16c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V8l-6-6zm2 16H8v-2h8v2zm0-4H8v-2h8v2zm-3-5V3.5L18.5 9H13z" fill="currentColor"/></svg>',
	enabled: (ctx) => previewFileId(ctx) !== null,
	default: DefaultType.DEFAULT,
	order: -100,
	exec: async (ctx) => {
		const fileId = previewFileId(ctx)
		if (fileId === null) return null
		const url = generateUrl(`/apps/${APP_ID}/preview/${fileId}`)
		window.open(url, '_blank', 'noopener,noreferrer')
		return null
	},
})
