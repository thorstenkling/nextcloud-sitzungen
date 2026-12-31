<?php

declare(strict_types=1);

namespace Service;

use OCA\Sitzungen\Service\RichTextSanitizer;
use PHPUnit\Framework\TestCase;

final class RichTextSanitizerTest extends TestCase {
	private RichTextSanitizer $sanitizer;

	protected function setUp(): void {
		$this->sanitizer = new RichTextSanitizer();
	}

	public function testColwidthIsKeptAndMirroredAsInlineWidth(): void {
		$html = '<table><tr><td colwidth="150">a</td><td colwidth="250">b</td></tr></table>';
		$out = $this->sanitizer->sanitize($html);
		$this->assertStringContainsString('colwidth="150"', $out);
		$this->assertStringContainsString('style="width: 150px"', $out);
		$this->assertStringContainsString('style="width: 250px"', $out);
	}

	public function testColwidthOfColspanCellIsSummed(): void {
		$html = '<table><tr><td colspan="2" colwidth="100,200">a</td></tr></table>';
		$out = $this->sanitizer->sanitize($html);
		$this->assertStringContainsString('colwidth="100,200"', $out);
		$this->assertStringContainsString('style="width: 300px"', $out);
	}

	public function testInvalidColwidthIsStripped(): void {
		$html = '<table><tr><td colwidth="150;position:fixed">a</td><td colwidth="abc">b</td></tr></table>';
		$out = $this->sanitizer->sanitize($html);
		$this->assertStringNotContainsString('colwidth', $out);
		$this->assertStringNotContainsString('style=', $out);
	}

	public function testIncomingStyleOnCellsIsReplacedByWidthOnly(): void {
		$html = '<table><tr><td colwidth="120" style="background-image:url(https://evil.example/x)">a</td></tr></table>';
		$out = $this->sanitizer->sanitize($html);
		$this->assertStringContainsString('style="width: 120px"', $out);
		$this->assertStringNotContainsString('evil.example', $out);
	}

	public function testTableWithoutColwidthGetsNoInlineWidth(): void {
		$html = '<table><tr><td>a</td></tr></table>';
		$out = $this->sanitizer->sanitize($html);
		$this->assertStringNotContainsString('style=', $out);
	}

	public function testDangerousContentIsStillRemoved(): void {
		$html = '<table><tr><td><script>alert(1)</script>text</td></tr></table>';
		$out = $this->sanitizer->sanitize($html);
		$this->assertStringNotContainsString('script', $out);
		$this->assertStringContainsString('text', $out);
	}
}
