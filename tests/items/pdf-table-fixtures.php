<?php

// Synthetic PDFs with tables at known positions, for the PDF table tests (pdf-tables.php) and the source pilot: every
// text is placed at its own position in millimetres from the top left, so a test knows where each cell is. tc-lib-pdf only,
// no network, no files outside the fonts folder.
if (!defined('K_PATH_FONTS')) define('K_PATH_FONTS', dirname(__DIR__, 2) . '/library/PdfFonts/');

final class PdfTableFixtures
{
	/**
	 * A PDF of pages, each a list of texts [x, y, text] in mm (font size 9 unless a fourth value gives it). $reverse writes
	 * the texts of every page in the reverse order, so a reader that follows the order of the file gets them wrong.
	 */
	public static function pdf(array $pages, bool $reverse = false, ?string $password = null, string $title = ''): string
	{
		$encrypt = $password !== null ? new \Com\Tecnick\Pdf\Encrypt\Encrypt(true, md5($title . json_encode($pages)), 2, ['print'], $password, 'owner-' . $password) : null;
		$pdf = new \Com\Tecnick\Pdf\Tcpdf('mm', true, true, true, '', $encrypt, ['allowedHosts' => [], 'allowedPaths' => [rtrim(K_PATH_FONTS, '/')]]);
		$pdf->setCreator('DEWAWI test');
		if ($title !== '') $pdf->setTitle($title);
		foreach ($pages as $texts) {
			$pdf->addPage(['format' => 'A4', 'autobreak' => false]);
			foreach ($reverse ? array_reverse($texts) : $texts as $text) {
				$font = $pdf->font->insert($pdf->pon, 'helvetica', '', $text[3] ?? 9);
				$pdf->page->addContent($font['out']);
				$pdf->page->addContent($pdf->getTextCell(txt: $text[2], posx: $text[0], posy: $text[1], width: 0, height: 0, drawcell: false));
			}
		}
		return $pdf->getOutPDFString();
	}

	/**
	 * The texts of a table: columns start at the x positions $columns (mm), the first row at $y, each row $step mm lower.
	 * Rows are lists of texts by column; null leaves a cell empty.
	 */
	public static function table(array $columns, float $y, array $rows, float $step = 7.0): array
	{
		$texts = [];
		foreach ($rows as $index => $row) foreach ($row as $column => $text) {
			if ($text !== null && $text !== '') $texts[] = [$columns[$column], $y + $index * $step, $text];
		}
		return $texts;
	}

	/**
	 * A one-page PDF written by hand with the content stream $content in Helvetica (F1), whose font maps the codes 0x20–0x7E
	 * to themselves and the code 0x07 to the control character U+0007, as fonts of real documents sometimes do. $padding
	 * goes into a stream no page uses, as the images of a large catalogue make it large without text.
	 */
	public static function raw(string $content, string $padding = ''): string
	{
		$cmap = "/CIDInit /ProcSet findresource begin 12 dict begin begincmap /CMapName /T def 1 begincodespacerange <00> <FF> endcodespacerange\n"
			. '2 beginbfrange <20> <7E> <0020> <07> <07> <0007> endbfrange endcmap CMapName currentdict /CMap defineresource pop end end';
		$objects = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
			'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /ToUnicode 6 0 R >>',
			'<< /Length ' . strlen($content) . " >>\nstream\n$content\nendstream", '<< /Length ' . strlen($cmap) . " >>\nstream\n$cmap\nendstream"];
		if ($padding !== '') $objects[] = '<< /Length ' . strlen($padding) . " >>\nstream\n$padding\nendstream";
		$pdf = "%PDF-1.4\n";
		$offsets = [];
		foreach ($objects as $index => $object) { $offsets[] = strlen($pdf); $pdf .= ($index + 1) . " 0 obj\n$object\nendobj\n"; }
		$xref = strlen($pdf);
		$pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
		foreach ($offsets as $offset) $pdf .= sprintf("%010d 00000 n \n", $offset);
		return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
	}

	/** A PDF whose only page is an image: a scan without a text layer. */
	public static function scan(): string
	{
		$chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
		$png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 40, 20, 8, 0, 0, 0, 0)) . $chunk('IDAT', gzcompress(str_repeat("\0" . str_repeat("\x80", 40), 20))) . $chunk('IEND', '');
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
}
