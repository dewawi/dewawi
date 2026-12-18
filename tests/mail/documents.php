<?php

// Synthetic documents for the tests of attachments and company knowledge: text PDFs page by page, a PDF that needs a
// password, an image-only "scan" and plain text. Generated with the PDF library of the application; nothing real.
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
if (!defined('K_PATH_FONTS')) define('K_PATH_FONTS', dirname(__DIR__, 2) . '/library/PdfFonts/');

final class TestDocuments
{
	/**
	 * A text PDF, one string per page (lines separated by \n), optionally with a title and a user password.
	 * @param string[] $pages
	 */
	public static function pdf(array $pages, string $title = '', ?string $password = null): string
	{
		$encrypt = $password !== null ? new \Com\Tecnick\Pdf\Encrypt\Encrypt(true, md5($title . implode('', $pages)), 2, ['print'], $password, 'owner-' . $password) : null;
		$pdf = new \Com\Tecnick\Pdf\Tcpdf('mm', true, true, true, '', $encrypt, ['allowedHosts' => [], 'allowedPaths' => [rtrim(K_PATH_FONTS, '/')]]);
		$pdf->setCreator('DEWAWI test');
		if ($title !== '') $pdf->setTitle($title);
		foreach ($pages as $text) {
			$pdf->addPage(['format' => 'A4', 'autobreak' => false]);
			$font = $pdf->font->insert($pdf->pon, 'helvetica', '', 11);
			$pdf->page->addContent($font['out']);
			$y = 20;
			foreach (explode("\n", $text) as $line) {
				$pdf->page->addContent($pdf->getTextCell(txt: $line === '' ? ' ' : $line, posx: 20, posy: $y, width: 170, height: 6, drawcell: false));
				$y += 7;
			}
		}
		return $pdf->getOutPDFString();
	}

	/** A PDF whose only page is an image: what a scan without a text layer looks like. */
	public static function scan(): string
	{
		$png = self::png();
		$path = tempnam(sys_get_temp_dir(), 'dwscan');
		file_put_contents($path, $png);
		try {
			$pdf = new \Com\Tecnick\Pdf\Tcpdf('mm', true, true, true, '', null, ['allowedHosts' => [], 'allowedPaths' => [rtrim(K_PATH_FONTS, '/'), dirname($path)]]);
			$pdf->addPage(['format' => 'A4', 'autobreak' => false]);
			$id = $pdf->image->add($path);
			$pdf->page->addContent($pdf->image->getSetImage($id, 20, 20, 170, 100, 297));
			return $pdf->getOutPDFString();
		} finally { unlink($path); }
	}

	// A small grey PNG, built without the GD extension.
	private static function png(): string
	{
		$chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
		$raw = str_repeat("\0" . str_repeat("\x80", 40), 20);
		return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 40, 20, 8, 0, 0, 0, 0)) . $chunk('IDAT', gzcompress($raw)) . $chunk('IEND', '');
	}
}
