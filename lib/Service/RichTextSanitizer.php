<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

/**
 * Sanitizes rich text (HTML) protocol content to a small whitelist of
 * formatting tags and attributes. Disallowed tags are unwrapped (their
 * text content is kept), dangerous tags are dropped with their content.
 * Attributes are stripped except an allowlist per tag (a[href],
 * img[src,alt], span[style] restricted to validated text/background
 * colors, td/th[colwidth] from the editor's column resizing, mirrored
 * as an inline width style for the read-only view and the PDF); URL
 * attributes are additionally checked against a scheme allowlist to block
 * javascript:/data: and similar. Plain text input passes through with
 * special characters escaped, so legacy plain text entries remain valid.
 */
class RichTextSanitizer {
	/** Tags kept in the output. */
	private const ALLOWED_TAGS = [
		'b', 'strong', 'i', 'em', 'u', 's',
		'ul', 'ol', 'li', 'br', 'p', 'div', 'span',
		'h1', 'h2', 'h3', 'h4', 'a', 'img', 'blockquote', 'code', 'pre',
		'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption',
	];

	/** Attributes kept per tag; everything else (event handlers, style, ...) is stripped. */
	private const ALLOWED_ATTRIBUTES = [
		'a' => ['href'],
		'img' => ['src', 'alt'],
		'span' => ['style'],
		'td' => ['colspan', 'rowspan', 'colwidth'],
		'th' => ['colspan', 'rowspan', 'scope', 'colwidth'],
	];

	/** URL schemes allowed in href/src; relative URLs (no scheme) are always allowed. */
	private const ALLOWED_SCHEMES = ['http', 'https', 'mailto'];

	/** Tags removed together with their whole content. */
	private const DROP_TAGS = [
		'script', 'style', 'iframe', 'object', 'embed',
		'form', 'input', 'button', 'textarea', 'select', 'link', 'meta',
	];

	/**
	 * @param string $html raw rich text or plain text
	 * @return string sanitized HTML safe to store and to embed into other HTML
	 */
	public function sanitize(string $html): string {
		if (trim($html) === '') {
			return '';
		}

		$doc = new \DOMDocument();
		$previous = libxml_use_internal_errors(true);
		$doc->loadHTML(
			'<?xml encoding="UTF-8"><html><body><div id="sz-rich-root">' . $html . '</div></body></html>',
			LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD,
		);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);

		$root = $doc->getElementById('sz-rich-root');
		if (!$root instanceof \DOMElement) {
			// unparseable input: fall back to escaped plain text
			return htmlspecialchars($html, ENT_QUOTES, 'UTF-8');
		}

		$this->sanitizeChildren($root);

		$out = '';
		foreach ($root->childNodes as $child) {
			$out .= $doc->saveHTML($child);
		}
		return trim($out);
	}

	private function sanitizeChildren(\DOMElement $parent): void {
		for ($child = $parent->firstChild; $child !== null;) {
			$next = $child->nextSibling;
			if ($child instanceof \DOMElement) {
				$tag = strtolower($child->tagName);
				if (in_array($tag, self::DROP_TAGS, true)) {
					$parent->removeChild($child);
				} else {
					// sanitize the subtree first so unwrapped children are clean
					$this->sanitizeChildren($child);
					if (in_array($tag, self::ALLOWED_TAGS, true)) {
						$this->sanitizeAttributes($child, $tag);
						if ($tag === 'img' && !$child->hasAttribute('src')) {
							// an image without a valid source is useless
							$parent->removeChild($child);
						} elseif ($tag === 'a' && !$child->hasAttribute('href')) {
							// a link without a valid target: keep the text
							while ($child->firstChild !== null) {
								$parent->insertBefore($child->firstChild, $child);
							}
							$parent->removeChild($child);
						}
					} else {
						// unwrap: keep the (already sanitized) children
						while ($child->firstChild !== null) {
							$parent->insertBefore($child->firstChild, $child);
						}
						$parent->removeChild($child);
					}
				}
			}
			$child = $next;
		}
	}

	private function sanitizeAttributes(\DOMElement $element, string $tag): void {
		$allowed = self::ALLOWED_ATTRIBUTES[$tag] ?? [];
		$remove = [];
		$cleanedStyle = null;
		foreach ($element->attributes as $attr) {
			if (!$attr instanceof \DOMAttr) {
				continue;
			}
			$name = strtolower($attr->nodeName);
			if (!in_array($name, $allowed, true)) {
				$remove[] = $attr->nodeName;
				continue;
			}
			if ($name === 'style') {
				// style is only allowlisted for span (text color); rebuild it
				// from scratch keeping nothing but a validated color.
				// Applied after the loop to avoid mutating the attribute
				// map while iterating it.
				$cleanedStyle = $this->sanitizeStyleValue($attr->nodeValue);
				if ($cleanedStyle === null) {
					$remove[] = $attr->nodeName;
				}
				continue;
			}
			if (($name === 'href' || $name === 'src') && !$this->isSafeUrl($attr->nodeValue)) {
				$remove[] = $attr->nodeName;
			}
			if (($name === 'colspan' || $name === 'rowspan') && !$this->isValidSpan($attr->nodeValue)) {
				$remove[] = $attr->nodeName;
			}
			if ($name === 'colwidth' && !$this->isValidColwidth($attr->nodeValue)) {
				$remove[] = $attr->nodeName;
			}
			if ($name === 'scope' && !in_array(strtolower($attr->nodeValue), ['row', 'col', 'rowgroup', 'colgroup'], true)) {
				$remove[] = $attr->nodeName;
			}
		}
		foreach ($remove as $name) {
			$element->removeAttribute($name);
		}
		if ($cleanedStyle !== null) {
			$element->setAttribute('style', $cleanedStyle);
		}
		if (($tag === 'td' || $tag === 'th') && $element->hasAttribute('colwidth')) {
			// Browsers ignore the colwidth attribute, so emit an inline
			// width as well: the resized columns then also render in the
			// read-only view and in the PDF. For colspan cells colwidth
			// holds one value per spanned column, the width is the sum.
			$width = array_sum(array_map('intval', explode(',', $element->getAttribute('colwidth'))));
			if ($width > 0) {
				$element->setAttribute('style', 'width: ' . $width . 'px');
			}
		}
	}

	/**
	 * Rebuilds a style attribute keeping only the "color" and
	 * "background-color" declarations with validated values (hex,
	 * rgb()/rgba() or a named color). Returns the cleaned declarations
	 * string, or null when nothing valid remains. All other properties
	 * (background-image, position, behavior/url tricks, ...) are dropped.
	 */
	private function sanitizeStyleValue(string $style): ?string {
		$kept = [];
		foreach (explode(';', $style) as $declaration) {
			$parts = explode(':', $declaration, 2);
			if (count($parts) !== 2) {
				continue;
			}
			$property = strtolower(trim($parts[0]));
			$value = trim($parts[1]);
			if (!in_array($property, ['color', 'background-color'], true) || !$this->isValidColorValue($value)) {
				continue;
			}
			$kept[$property] = $value;
		}
		if ($kept === []) {
			return null;
		}
		$out = [];
		foreach ($kept as $property => $value) {
			$out[] = $property . ': ' . $value;
		}
		return implode('; ', $out);
	}

	/**
	 * Validates a CSS color value: hex notation, rgb()/rgba() with numeric
	 * channels, or a small set of named colors. Anything else (url(),
	 * expression(), var() with external input, ...) is rejected.
	 */
	private function isValidColorValue(string $value): bool {
		$lower = strtolower($value);
		if (preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/', $lower) === 1) {
			return true;
		}
		if (preg_match('/^rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*(?:,\s*(?:0|1|0?\.\d+)\s*)?\)$/', $lower) === 1) {
			return true;
		}
		return in_array($lower, [
			'black', 'white', 'red', 'green', 'blue', 'yellow', 'orange',
			'purple', 'gray', 'grey', 'silver', 'maroon', 'navy', 'teal',
			'olive', 'lime', 'aqua', 'fuchsia',
		], true);
	}

	/**
	 * Validates colspan/rowspan values: must be a positive integer (1-100).
	 */
	private function isValidSpan(string $value): bool {
		$trimmed = trim($value);
		if (preg_match('/^\d+$/', $trimmed) !== 1) {
			return false;
		}
		$int = (int)$trimmed;
		return $int >= 1 && $int <= 100;
	}

	/**
	 * Validates colwidth values written by the editor's column resizing:
	 * one pixel width per spanned column, comma-separated (0 means the
	 * column has no explicit width). Each value must be 0-9999.
	 */
	private function isValidColwidth(string $value): bool {
		$trimmed = trim($value);
		if (preg_match('/^\d{1,4}(,\d{1,4})*$/', $trimmed) !== 1) {
			return false;
		}
		foreach (explode(',', $trimmed) as $part) {
			if ((int)$part > 9999) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Checks a URL attribute value against the scheme allowlist. Relative
	 * URLs (no scheme) are allowed; control characters and whitespace are
	 * removed before the check so obfuscated schemes (java\nscript:) are
	 * caught. HTML entities are already decoded by DOMDocument.
	 */
	private function isSafeUrl(string $url): bool {
		$check = preg_replace('/[\x00-\x20]+/', '', $url) ?? '';
		if ($check === '') {
			return false;
		}
		if (preg_match('/^([a-zA-Z][a-zA-Z0-9+.\-]*):/', $check, $m) !== 1) {
			// no scheme: relative URL
			return true;
		}
		return in_array(strtolower($m[1]), self::ALLOWED_SCHEMES, true);
	}
}
