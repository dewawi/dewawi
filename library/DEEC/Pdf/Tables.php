<?php

/**
 * The tables of a text PDF, built only from the positions of its words: pdftotext -bbox-layout (DEEC_Pdf_Reader, the
 * same reader, limits and operator switch as the text of documents) gives every word with its box, and the words become
 * lines by their vertical overlap, cells by their gaps, columns by the cells that line up over several lines, and a
 * table by consecutive lines in the same columns. The lines above the first data line are its header: the first line
 * with a number in another column than the first, or with a digit in its first cell (an article or model number), so a
 * row whose price is a text such as "auf Anfrage" stays a row. A table that goes on with the same columns on the next
 * page continues, with or without its header repeated. Nothing is ever
 * assigned by the order of the text in the file: a cell that is not clearly in one column is marked unclear and never
 * used. Every cell keeps its page and box (in points from the top left) as its source. Pages without text need OCR,
 * which DEWAWI does not do; they are named and not read. The words are foreign data: kept as text, never interpreted.
 *
 * Result: status ok (every page read has text), partial (pages without text or more pages than PAGES), scan (no page
 * has text), protected, defect (not a readable PDF), limit (too large, too much output, too many words or cells, too
 * slow), unavailable (no reader) or failed (the bytes are not the expected ones, or the reader failed); pages with their
 * state ok or ocr; tables with their columns (box, header levels top to bottom and joined) and numbered rows of cells,
 * each with an id (t1.r2.c0), column, text, page and box; sha256 of the result.
 */
final class DEEC_Pdf_Tables
{
	public const FORMAT = 'dewawi-pdf-tables';
	public const VERSION = 1;
	// The library stores documents of at most this size (Mail_Service_Text::SIZE).
	public const SIZE = 10485760;
	public const PAGES = 200;
	// Pages per run of the reader, and the limits of one run and of a whole document.
	private const BLOCK = 5;
	private const OUTPUT = 4194304;
	private const SECONDS = 10;
	private const MEMORY = 536870912;
	private const BUDGET = 120;
	public const RESULT = 8388608;
	private const WORDS = 20000;
	private const CELLS = 5000;
	// Words read and table cells kept over the whole document, which bound its memory and time.
	private const DOCUMENT_WORDS = 200000;
	private const DOCUMENT_CELLS = 50000;
	// A word is kept with at most this many characters.
	private const TEXT = 200;
	// A page with fewer letters or digits than this has no usable text (as Mail_Service_Text).
	private const PAGE_TEXT = 20;
	// Words closer than this share of their height belong to one cell; lines closer than this share follow each other.
	private const WORD_GAP = 0.6;
	private const LINE_GAP = 2.5;

	/**
	 * The tables of the PDF $bytes, which must have the SHA-256 $sha256 (the one of the stored version).
	 * @return array{format: string, version: int, status: string, more: bool, pages: array, tables: array, sha256: ?string}
	 */
	public static function read(string $bytes, string $sha256): array
	{
		$result = ['format' => self::FORMAT, 'version' => self::VERSION, 'status' => 'ok', 'more' => false, 'pages' => [], 'tables' => []];
		$stop = static fn(string $status): array => ['status' => $status, 'more' => false, 'pages' => [], 'tables' => []] + $result + ['sha256' => null];
		if (!hash_equals($sha256, hash('sha256', $bytes))) return $stop('failed');
		if (strlen($bytes) > self::SIZE) return $stop('limit');
		if (!str_starts_with(ltrim(substr($bytes, 0, 1024)), '%PDF-')) return $stop('defect');
		$reader = DEEC_Pdf_Reader::reader();
		if ($reader === null) return $stop('unavailable');
		$started = microtime(true);
		$found = [];
		$words = $cells = 0;
		// One page beyond the limit tells whether there are more. Each block becomes its pages and tables before the next is
		// read, so only the words of one block are held at a time.
		for ($first = 1; $first <= self::PAGES + 1; $first += self::BLOCK) {
			if (microtime(true) - $started > self::BUDGET) return $stop('limit');
			$last = min($first + self::BLOCK - 1, self::PAGES + 1);
			$run = DEEC_Pdf_Reader::run($reader, ['-bbox-layout', '-enc', 'UTF-8', '-f', (string)$first, '-l', (string)$last], $bytes, self::OUTPUT, self::SECONDS, self::MEMORY);
			// A block after the last page: the reader refuses its range.
			if ($run['status'] === 'failed' && $first > 1 && str_contains($run['error'], 'Wrong page range')) break;
			if ($run['status'] === 'limit') return $stop('limit');
			if ($run['status'] !== 'ok') return $stop(preg_match('/password|permission|copying/i', $run['error']) ? 'protected' : 'defect');
			$block = self::words($run['output'], $first);
			unset($run);
			if (!is_array($block)) return $stop($block);
			foreach ($block as $number => $page) {
				if ($number > self::PAGES) { $result['more'] = true; break; }
				if (microtime(true) - $started > self::BUDGET || ($words += count($page['words'])) > self::DOCUMENT_WORDS) return $stop('limit');
				$letters = 0;
				foreach ($page['words'] as $word) $letters += (int)preg_match_all('/[\p{L}\p{N}]/u', $word['text']);
				$state = $letters < self::PAGE_TEXT ? 'ocr' : 'ok';
				$tables = $state === 'ok' ? self::tables(self::lines($page['words']), $number) : [];
				if ($tables === null) return $stop('limit');
				$result['pages'][] = ['page' => $number, 'width' => self::round($page['width']), 'height' => self::round($page['height']), 'state' => $state, 'words' => count($page['words']), 'tables' => count($tables)];
				foreach ($tables as $table) {
					foreach ($table['rows'] as $row) $cells += count($row['cells']);
					$found[] = $table;
				}
				if ($cells > self::DOCUMENT_CELLS) return $stop('limit');
			}
			$count = count($block);
			unset($block);
			if ($count < $last - $first + 1) break;
		}
		if (!$result['pages']) return $stop('defect');
		$result['tables'] = self::continued($found);
		$ocr = count(array_filter($result['pages'], static fn($page) => $page['state'] === 'ocr'));
		$result['status'] = $ocr === count($result['pages']) ? 'scan' : ($ocr || $result['more'] ? 'partial' : 'ok');
		$json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		if (strlen($json) > self::RESULT) return $stop('limit');
		return $result + ['sha256' => hash('sha256', $json)];
	}

	/**
	 * The words of the pages of one reader run, read as a stream: only page and word elements count, the head with the
	 * document's metadata is skipped. Returns page number => [width, height, words], or the status defect or limit.
	 */
	private static function words(string $xhtml, int $first): array|string
	{
		$previous = libxml_use_internal_errors(true);
		$reader = new XMLReader();
		try {
			// The reader writes control characters of a font's text as they are, which XML does not allow; a word drops them
			// anyway. Removed byte by byte: these bytes never occur inside a UTF-8 sequence.
			$xhtml = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $xhtml);
			if ($xhtml === null || !$reader->XML($xhtml, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) return 'defect';
			$pages = [];
			$number = $first - 1;
			while (@$reader->read()) {
				if ($reader->nodeType !== XMLReader::ELEMENT) continue;
				if ($reader->localName === 'head') { $reader->next(); continue; }
				if ($reader->localName === 'page') {
					$pages[++$number] = ['width' => (float)$reader->getAttribute('width'), 'height' => (float)$reader->getAttribute('height'), 'words' => []];
				} elseif ($reader->localName === 'word' && isset($pages[$number])) {
					if (count($pages[$number]['words']) >= self::WORDS) return 'limit';
					$box = [];
					foreach (['xMin', 'yMin', 'xMax', 'yMax'] as $name) {
						$value = $reader->getAttribute($name);
						if ($value === null || !is_numeric($value)) return 'defect';
						$box[] = (float)$value;
					}
					$text = trim(preg_replace('/[^\P{Cc}]|\p{Cf}/u', '', mb_substr($reader->readString(), 0, self::TEXT)) ?? '');
					if ($text === '' || $box[2] < $box[0] || $box[3] < $box[1]) continue;
					$pages[$number]['words'][] = ['text' => $text, 'x0' => $box[0], 'y0' => $box[1], 'x1' => $box[2], 'y1' => $box[3]];
				}
			}
			return libxml_get_errors() ? 'defect' : $pages;
		} finally {
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
	}

	/** The lines of a page, top to bottom, each with its cells (words close to each other) from left to right. */
	private static function lines(array $words): array
	{
		usort($words, static fn($a, $b) => [$a['y0'] + $a['y1'], $a['x0']] <=> [$b['y0'] + $b['y1'], $b['x0']]);
		$lines = [];
		foreach ($words as $word) {
			$line = array_key_last($lines);
			// A word belongs to the line it overlaps vertically by at least half of the lower of both heights.
			if ($line !== null) {
				$overlap = min($word['y1'], $lines[$line]['y1']) - max($word['y0'], $lines[$line]['y0']);
				if ($overlap >= 0.5 * min($word['y1'] - $word['y0'], $lines[$line]['y1'] - $lines[$line]['y0'])) {
					$lines[$line]['words'][] = $word;
					$lines[$line]['y0'] = min($lines[$line]['y0'], $word['y0']);
					$lines[$line]['y1'] = max($lines[$line]['y1'], $word['y1']);
					continue;
				}
			}
			$lines[] = ['y0' => $word['y0'], 'y1' => $word['y1'], 'words' => [$word]];
		}
		foreach ($lines as &$line) {
			usort($line['words'], static fn($a, $b) => $a['x0'] <=> $b['x0']);
			$line['cells'] = [];
			foreach ($line['words'] as $word) {
				$cell = array_key_last($line['cells']);
				if ($cell !== null && $word['x0'] - $line['cells'][$cell]['x1'] <= self::WORD_GAP * ($word['y1'] - $word['y0'])) {
					$line['cells'][$cell]['text'] .= ' ' . $word['text'];
					$line['cells'][$cell]['x1'] = max($line['cells'][$cell]['x1'], $word['x1']);
					$line['cells'][$cell]['y0'] = min($line['cells'][$cell]['y0'], $word['y0']);
					$line['cells'][$cell]['y1'] = max($line['cells'][$cell]['y1'], $word['y1']);
				} else $line['cells'][] = $word;
			}
			unset($line['words']);
		}
		return $lines;
	}

	/**
	 * The tables of one page: runs of lines without a larger gap that hold at least two lines with two or more cells,
	 * from the first such line on, followed by the lines below within the width of the table (a last row with only some
	 * cells filled). Their columns come from the lines with the most cells; every other cell belongs to the one column it
	 * overlaps. Null when the page has more cells than allowed.
	 */
	private static function tables(array $lines, int $page): ?array
	{
		if (array_sum(array_map(static fn($line) => count($line['cells']), $lines)) > self::CELLS) return null;
		$heights = array_map(static fn($line) => $line['y1'] - $line['y0'], $lines);
		sort($heights);
		$height = $heights ? $heights[intdiv(count($heights), 2)] : 0;
		$runs = [];
		foreach ($lines as $index => $line) {
			$run = array_key_last($runs);
			if ($run !== null && $line['y0'] - $lines[$index - 1]['y1'] <= self::LINE_GAP * $height) $runs[$run][] = $line;
			else $runs[] = [$line];
		}
		$tables = [];
		foreach ($runs as $run) {
			$multi = array_keys(array_filter($run, static fn($line) => count($line['cells']) >= 2));
			if (count($multi) < 2) continue;
			$table = self::table(array_slice($run, $multi[0]), end($multi) - $multi[0], $page);
			if ($table !== null) $tables[] = $table;
		}
		return $tables;
	}

	/**
	 * One table from its lines, of which those after $last count only while within the width of the table; null when its
	 * columns are not clear (cells of the widest lines overlap).
	 */
	private static function table(array $lines, int $last, int $page): ?array
	{
		$most = max(array_map(static fn($line) => count($line['cells']), $lines));
		$columns = [];
		foreach ($lines as $line) {
			if (count($line['cells']) !== $most) continue;
			foreach ($line['cells'] as $index => $cell) {
				$columns[$index] = isset($columns[$index]) ? ['x0' => min($columns[$index]['x0'], $cell['x0']), 'x1' => max($columns[$index]['x1'], $cell['x1'])] : ['x0' => $cell['x0'], 'x1' => $cell['x1']];
			}
		}
		for ($index = 1; $index < $most; $index++) if ($columns[$index]['x0'] <= $columns[$index - 1]['x1']) return null;
		foreach ($lines as $index => $line) {
			if ($index <= $last) continue;
			foreach ($line['cells'] as $cell) {
				if ($cell['x0'] < $columns[0]['x0'] || $cell['x1'] > $columns[$most - 1]['x1']) { $lines = array_slice($lines, 0, $index); break 2; }
			}
		}
		// Every line as its cells by column; a cell over several columns spans them, one outside every column is unclear.
		$rows = [];
		foreach ($lines as $line) {
			$cells = [];
			foreach ($line['cells'] as $cell) {
				$hit = array_keys(array_filter($columns, static fn($column) => min($cell['x1'], $column['x1']) - max($cell['x0'], $column['x0']) > 0));
				$cells[] = ['cell' => $cell, 'columns' => $hit];
			}
			$rows[] = ['y0' => $line['y0'], 'y1' => $line['y1'], 'cells' => $cells];
		}
		// The header: the lines above the first data line, one with a number in a column other than the first or with a
		// digit in its first cell; else the first line.
		$header = 1;
		foreach ($rows as $index => $row) {
			foreach ($row['cells'] as $cell) {
				if (count($cell['columns']) !== 1) continue;
				if ($cell['columns'][0] > 0 ? preg_match('/^[-+−]?\d/u', $cell['cell']['text']) : preg_match('/\d/u', $cell['cell']['text'])) { $header = $index; break 2; }
			}
		}
		$levels = array_fill(0, $most, []);
		foreach (array_slice($rows, 0, $header) as $row) foreach ($row['cells'] as $cell) {
			foreach ($cell['columns'] as $column) $levels[$column][] = $cell['cell']['text'];
		}
		$table = ['page' => $page, 'pages' => [$page], 'continued' => false, 'columns' => [], 'rows' => []];
		foreach ($columns as $index => $column) {
			$table['columns'][] = ['column' => $index, 'x0' => self::round($column['x0']), 'x1' => self::round($column['x1']), 'header' => $levels[$index], 'title' => implode(' ', $levels[$index])];
		}
		foreach (array_slice($rows, $header) as $row) {
			$cells = [];
			foreach ($row['cells'] as $cell) {
				$one = count($cell['columns']) === 1;
				$entry = ['column' => $one ? $cell['columns'][0] : null, 'text' => $cell['cell']['text'], 'page' => $page, 'box' => array_map([self::class, 'round'], [$cell['cell']['x0'], $cell['cell']['y0'], $cell['cell']['x1'], $cell['cell']['y1']]), 'state' => $one ? 'ok' : 'unclear'];
				// Two cells in one column are one cell with a wider gap, e.g. a value and its unit.
				$last = array_key_last($cells);
				if ($one && $last !== null && $cells[$last]['column'] === $entry['column'] && $cells[$last]['state'] === 'ok') {
					$cells[$last]['text'] .= ' ' . $entry['text'];
					$cells[$last]['box'] = [$cells[$last]['box'][0], min($cells[$last]['box'][1], $entry['box'][1]), $entry['box'][2], max($cells[$last]['box'][3], $entry['box'][3])];
				} else $cells[] = $entry;
			}
			$table['rows'][] = ['page' => $page, 'y0' => self::round($row['y0']), 'y1' => self::round($row['y1']), 'cells' => $cells];
		}
		return $table;
	}

	/**
	 * Tables with their continuations: the first table of a page goes on the last one of the page before when both have
	 * the same columns (each overlapping the other by more than half of the narrower) and the second repeats the header
	 * or has none.
	 */
	private static function continued(array $tables): array
	{
		$result = [];
		foreach ($tables as $index => $table) {
			$last = array_key_last($result);
			$first = $index === 0 || $tables[$index - 1]['page'] !== $table['page'];
			$titles = array_column($table['columns'], 'title');
			if ($last !== null && $first && end($result[$last]['pages']) === $table['page'] - 1 && self::same($result[$last]['columns'], $table['columns'])
				&& ($titles === array_column($result[$last]['columns'], 'title') || !array_filter($titles, 'strlen'))) {
				$result[$last]['pages'][] = $table['page'];
				$result[$last]['continued'] = true;
				$result[$last]['rows'] = array_merge($result[$last]['rows'], $table['rows']);
				continue;
			}
			$result[] = $table;
		}
		// Numbers for the source of a value: table, row and cell id (t1.r2.c0; an unclear cell u and its place in the row).
		foreach ($result as $index => &$table) {
			$table = ['table' => $index + 1] + $table;
			unset($table['page']);
			foreach ($table['rows'] as $number => &$row) {
				$row = ['row' => $number + 1] + $row;
				foreach ($row['cells'] as $place => &$cell) $cell = ['id' => 't' . ($index + 1) . '.r' . ($number + 1) . '.' . ($cell['column'] === null ? 'u' . $place : 'c' . $cell['column'])] + $cell;
				unset($cell);
			}
			unset($row);
		}
		unset($table);
		return $result;
	}

	private static function same(array $a, array $b): bool
	{
		if (count($a) !== count($b)) return false;
		foreach ($a as $index => $column) {
			$overlap = min($column['x1'], $b[$index]['x1']) - max($column['x0'], $b[$index]['x0']);
			if ($overlap <= 0.5 * min($column['x1'] - $column['x0'], $b[$index]['x1'] - $b[$index]['x0'])) return false;
		}
		return true;
	}

	private static function round(float $value): float { return round($value, 2); }
}
