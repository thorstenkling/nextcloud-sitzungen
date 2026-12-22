<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

/**
 * Sanitizes rich text (HTML) protocol content to a small whitelist of
 * formatting tags without any attributes. Disallowed tags are unwrapped
 * (their text content is kept), dangerous tags are dropped with their
 * content. Plain text input passes through with special characters
 * escaped, so legacy plain text entries remain valid.
 */
class RichTextSanitizer {
	/** Tags kept in the output, all attributes are stripped. */
	private const ALLOWED_TAGS = [
		'b', 'strong', 'i', 'em', 'u', 's',
		'ul', 'ol', 'li', 'br', 'p', 'div', 'span',
	];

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
						while ($child->attributes->length > 0) {
							$attr = $child->attributes->item(0);
							if ($attr instanceof \DOMAttr) {
								$child->removeAttributeNode($attr);
							}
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
}
