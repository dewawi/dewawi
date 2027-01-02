<?php

/**
 * The tables of a text PDF, built only from the positions of its words: pdftotext -bbox-layout (DEEC_Pdf_Reader, the
 * same reader, limits and operator switch as the text of documents) gives every word with its box, and the words become
 * lines by their vertical overlap, cells by their gaps, columns by the cells that line up over several lines, and a
 * table by consecutive lines in the same columns. The lines above the first data line are its header: the first line
 * with a number in another column than the first, or with a digit in its first cell (an article or model number), so a
 * row whose price is a text such as "auf Anfrage" stays a row. A table that goes on with the same columns on the next
 * page continues, with or without its header repeated. Text between two tables of a page (a line after the rows of a
 * table in which no cell stands in exactly one of its columns, such as notes) ends the table. Nothing is ever assigned
 * by the order of the text in the file: a cell that is not clearly in one column, and one whose words stand above each
 * other (two values in one place, such as the value of a variant above the normal one, in one line or in two lines that
 * overlap), is marked unclear and never used; lines that look like a table whose columns are not clear make their page
 * unclear. Every cell keeps its page and box (in points from the top left) as its source. Pages without text need OCR,
 * which DEWAWI does not do; they are named and not read. The words are foreign data: kept as text, never interpreted.
 *
 * Result: status ok (every page read has text and clear columns), partial (pages without text or unclear, or more
 * pages than PAGES), scan (no page has text), protected, defect (not a readable PDF), limit (too large, too much output,
 * too many words or cells, too slow), unavailable (no reader) or failed (the bytes are not the expected ones, or the
 * reader failed); pages with their state ok, ocr or unclear; tables with their columns (box, header levels top to bottom
 * and joined) and numbered rows of cells, each with an id (t1.r2.c0), column, text, page, box and state ok or unclear,
 * a row below a section title with that title as its heading (text and page); sha256 of the result.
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
	// Words that state from when a document is valid, directly followed by the date (a price list's date, B1): general
	// wording in the languages of manufacturer documents, never one manufacturer's. A page that names more different dates
	// than DATES this way states no validity, and its dates are dropped.
	private const VALIDITY = [
		'de' => ['gültig ab', 'gültig vom', 'gültig seit', 'gilt ab', 'preisstand', 'stand'],
		'en' => ['valid from', 'valid as of', 'effective from', 'effective as of', 'effective', 'as of'],
		'it' => ['valido dal', 'valida dal', 'validi dal', 'valide dal', 'validità dal', 'in vigore dal', 'a partire dal', 'decorrenza'],
		'fr' => ['valable à partir du', 'valables à partir du', 'valable dès le', 'en vigueur au', 'en vigueur à partir du', 'à partir du'],
		'es' => ['válido desde', 'válida desde', 'válidos desde', 'válidas desde', 'vigente desde', 'a partir del'],
		'nl' => ['geldig vanaf', 'geldig per'],
	];
	private const MONTHS = [
		'januar' => 1, 'jänner' => 1, 'februar' => 2, 'märz' => 3, 'april' => 4, 'mai' => 5, 'juni' => 6, 'juli' => 7, 'august' => 8, 'september' => 9, 'oktober' => 10, 'november' => 11, 'dezember' => 12,
		'january' => 1, 'february' => 2, 'march' => 3, 'may' => 5, 'june' => 6, 'july' => 7, 'october' => 10, 'december' => 12,
		'gennaio' => 1, 'febbraio' => 2, 'marzo' => 3, 'aprile' => 4, 'maggio' => 5, 'giugno' => 6, 'luglio' => 7, 'agosto' => 8, 'settembre' => 9, 'ottobre' => 10, 'novembre' => 11, 'dicembre' => 12,
		'janvier' => 1, 'février' => 2, 'mars' => 3, 'avril' => 4, 'juin' => 6, 'juillet' => 7, 'août' => 8, 'septembre' => 9, 'octobre' => 10, 'décembre' => 12,
		'enero' => 1, 'febrero' => 2, 'abril' => 4, 'mayo' => 5, 'julio' => 7, 'septiembre' => 9, 'setiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12,
		'januari' => 1, 'februari' => 2, 'maart' => 3, 'mei' => 5, 'augustus' => 8,
	];
	private const DATES = 5;
	private static ?string $validity = null;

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
			$block = self::parse($run['output'], $first, self::PAGES);
			unset($run);
			if (!is_array($block)) return $stop($block);
			foreach ($block['pages'] as $page) {
				if (microtime(true) - $started > self::BUDGET || ($words += $page['words']) > self::DOCUMENT_WORDS) return $stop('limit');
				$result['pages'][] = $page;
			}
			foreach ($block['tables'] as $table) {
				foreach ($table['rows'] as $row) $cells += count($row['cells']);
				$found[] = $table;
			}
			if ($cells > self::DOCUMENT_CELLS) return $stop('limit');
			if ($block['more']) { $result['more'] = true; break; }
			if ($block['count'] < $last - $first + 1) break;
		}
		if (!$result['pages']) return $stop('defect');
		$result['tables'] = self::continued($found);
		$ocr = count(array_filter($result['pages'], static fn($page) => $page['state'] === 'ocr'));
		$open = count(array_filter($result['pages'], static fn($page) => $page['state'] !== 'ok'));
		$result['status'] = $ocr === count($result['pages']) ? 'scan' : ($open || $result['more'] ? 'partial' : 'ok');
		$json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		if (strlen($json) > self::RESULT) return $stop('limit');
		return $result + ['sha256' => hash('sha256', $json)];
	}

	/**
	 * Pages $first to $last (at most BLOCK) of the PDF open as $file, for reading a large document in parts: the same
	 * reader, limits per run and rules as read(), with the pages read (count) and the tables of these pages before they
	 * are joined across pages (merge()). State ok, end (no page from $first on, as the reader names it for exactly this
	 * range), protected, defect, limit or failed; a run that gives fewer pages than asked for reached the end of the
	 * document. Limits over the whole document are the caller's.
	 * @param resource $file
	 * @return array{state: string, count: int, pages: array, tables: array, words: int, cells: int}
	 */
	public static function block(string $reader, $file, int $first, int $last): array
	{
		if ($first < 1 || $last < $first || $last - $first >= self::BLOCK) throw new InvalidArgumentException('Invalid page range');
		$none = static fn(string $state): array => ['state' => $state, 'count' => 0, 'pages' => [], 'tables' => [], 'words' => 0, 'cells' => 0];
		$run = DEEC_Pdf_Reader::runHandle($reader, ['-bbox-layout', '-enc', 'UTF-8', '-f', (string)$first, '-l', (string)$last], $file, self::OUTPUT, self::SECONDS, self::MEMORY);
		// The end only on the reader's own message for this range and a last page before it: a text of the document that
		// reaches the error output never ends the reading early.
		if ($run['status'] === 'failed' && preg_match('/\A(?:Command Line Error: )?Wrong page range given: the first page \((\d{1,9})\) can not be after the last page \((\d{1,9})\)\.\n?\z/', $run['error'], $range)
			&& (int)$range[1] === $first && (int)$range[2] < $first) return $none('end');
		if ($run['status'] === 'limit') return $none('limit');
		if ($run['status'] !== 'ok') return $none(preg_match('/password|permission|copying/i', $run['error']) ? 'protected' : 'defect');
		$block = self::parse($run['output'], $first, $last);
		unset($run);
		if (!is_array($block)) return $none($block);
		$cells = 0;
		foreach ($block['tables'] as $table) foreach ($table['rows'] as $row) $cells += count($row['cells']);
		return ['state' => 'ok', 'count' => $block['count'], 'pages' => $block['pages'], 'tables' => $block['tables'], 'words' => array_sum(array_column($block['pages'], 'words')), 'cells' => $cells];
	}

	/** The tables of consecutive blocks (block(), in page order) joined across pages and numbered as in read(). */
	public static function merge(array $tables): array
	{
		return self::continued($tables);
	}

	/**
	 * The pages and tables of one reader run that started at page $first; pages after $last are only counted (more).
	 * Returns the status defect or limit instead when the output is no readable result or a page has too many words or
	 * cells.
	 * @return array{count: int, more: bool, pages: array, tables: array}|string
	 */
	private static function parse(string $xhtml, int $first, int $last): array|string
	{
		$block = self::words($xhtml, $first);
		if (!is_array($block)) return $block;
		$result = ['count' => count($block), 'more' => false, 'pages' => [], 'tables' => []];
		foreach ($block as $number => $page) {
			if ($number > $last) { $result['more'] = true; break; }
			$letters = 0;
			foreach ($page['words'] as $word) $letters += (int)preg_match_all('/[\p{L}\p{N}]/u', $word['text']);
			$state = $letters < self::PAGE_TEXT ? 'ocr' : 'ok';
			$lines = $state === 'ok' ? self::lines($page['words']) : [];
			$read = $state === 'ok' ? self::tables($lines, $number) : ['tables' => [], 'unclear' => false];
			if ($read === null) return 'limit';
			$tables = $read['tables'];
			if ($read['unclear']) $state = 'unclear';
			// The dates a page names as its validity are kept also when its cells are unclear; only a page that has any has them.
			$dates = self::dates($lines);
			$result['pages'][] = ['page' => $number, 'width' => self::round($page['width']), 'height' => self::round($page['height']), 'state' => $state, 'words' => count($page['words']), 'tables' => count($tables)]
				+ ($dates ? ['dates' => $dates] : []);
			array_push($result['tables'], ...$tables);
		}
		return $result;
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
					if (!self::beside($line['cells'][$cell], $word)) $line['cells'][$cell]['stacked'] = true;
					$line['cells'][$cell]['text'] .= ' ' . $word['text'];
					$line['cells'][$cell]['x1'] = max($line['cells'][$cell]['x1'], $word['x1']);
					$line['cells'][$cell]['y0'] = min($line['cells'][$cell]['y0'], $word['y0']);
					$line['cells'][$cell]['y1'] = max($line['cells'][$cell]['y1'], $word['y1']);
				} else $line['cells'][] = $word + ['stacked' => false];
			}
			unset($line['words']);
		}
		return $lines;
	}

	/**
	 * The tables of one page: runs of lines without a larger gap that hold at least two lines with two or more cells,
	 * from the first such line on, followed by the lines below within the width of the table (a last row with only some
	 * cells filled). Their columns come from the lines with the most cells; every other cell belongs to the one column it
	 * overlaps. Unclear when such lines give no table (their columns are not clear); null when the page has more cells
	 * than allowed.
	 * @return array{tables: array, unclear: bool}|null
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
		$unclear = false;
		foreach ($runs as $run) foreach (self::parts($run) as $part) {
			$multi = array_keys(array_filter($part, static fn($line) => count($line['cells']) >= 2));
			if (count($multi) < 2) continue;
			$table = self::table(array_slice($part, $multi[0]), end($multi) - $multi[0], $page);
			if ($table !== null) $tables[] = $table;
			else $unclear = true;
		}
		return ['tables' => $tables, 'unclear' => $unclear];
	}

	/**
	 * A run of lines as its parts that can each be one table: after a data line (as in the header rule of table()), a line
	 * in which no cell stands in exactly one of the columns of the widest lines so far and one reaches beyond all cells of
	 * the lines with two or more cells is text (notes between two tables of a page). It ends the part, and the next part
	 * starts at the first line after it that is no such text.
	 */
	private static function parts(array $run): array
	{
		$parts = [];
		$part = [];
		$columns = null;
		$rows = false;
		foreach ($run as $line) {
			$count = count($line['cells']);
			if ($rows && $count < count($columns) && self::text($line['cells'], $columns, $left, $right)) {
				if ($part) $parts[] = $part;
				$part = [];
				continue;
			}
			if (!$part) { $columns = null; $rows = false; }
			$part[] = $line;
			if ($count < 2) continue;
			foreach ($line['cells'] as $index => $cell) $rows = $rows || preg_match($index > 0 ? '/^[-+−]?\d/u' : '/\d/u', $cell['text']);
			$left = $columns === null ? $line['cells'][0]['x0'] : min($left, $line['cells'][0]['x0']);
			$right = $columns === null ? end($line['cells'])['x1'] : max($right, end($line['cells'])['x1']);
			if ($columns !== null && $count < count($columns)) continue;
			if ($columns === null || $count > count($columns)) $columns = array_map(static fn($cell) => ['x0' => $cell['x0'], 'x1' => $cell['x1']], $line['cells']);
			else foreach ($line['cells'] as $index => $cell) $columns[$index] = ['x0' => min($columns[$index]['x0'], $cell['x0']), 'x1' => max($columns[$index]['x1'], $cell['x1'])];
		}
		if ($part) $parts[] = $part;
		return $parts;
	}

	/**
	 * Whether the cells of a line are text beside the columns: none overlaps exactly one, and one reaches beyond $left to
	 * $right by more than the gap between two words.
	 */
	private static function text(array $cells, array $columns, float $left, float $right): bool
	{
		$beyond = false;
		foreach ($cells as $cell) {
			if (count(array_filter($columns, static fn($column) => min($cell['x1'], $column['x1']) - max($cell['x0'], $column['x0']) > 0)) === 1) return false;
			$gap = self::WORD_GAP * ($cell['y1'] - $cell['y0']);
			$beyond = $beyond || $cell['x0'] < $left - $gap || $cell['x1'] > $right + $gap;
		}
		return $beyond;
	}

	/** Whether two boxes stand beside each other: they overlap vertically by at least half of the lower one. */
	private static function beside(array $a, array $b): bool
	{
		return min($a['y1'], $b['y1']) - max($a['y0'], $b['y0']) >= 0.5 * min($a['y1'] - $a['y0'], $b['y1'] - $b['y0']);
	}

	/**
	 * One table from its lines, of which those after $last count only while within the width of the table. Its columns
	 * are those of the widest lines, or, when these do not line up (a table in which no line fills every column), the
	 * ranges of overlapping cells of all lines with two or more cells; null when neither gives clear columns. A wider line
	 * that is no row of the table, such as the labels of a drawing above it, sets columns between which the values of the
	 * rows fall: the columns of the lines of the most frequent width take their place when they leave fewer cells outside
	 * every column.
	 */
	private static function table(array $lines, int $last, int $page): ?array
	{
		$counts = array_map(static fn($line) => count($line['cells']), $lines);
		$most = max($counts);
		$widths = array_count_values(array_filter($counts, static fn($count) => $count >= 2));
		krsort($widths);
		$frequent = array_search(max($widths), $widths, true);
		// When neither lines up (a head and a row with a text split by a wide gap each hold one cell more than the rows, in
		// other places), the columns of the lines of the most frequent width.
		$columns = self::grid($lines, $most) ?? self::ranges(array_slice($lines, 0, $last + 1)) ?? ($frequent !== $most ? self::grid($lines, $frequent) : null);
		if ($columns === null) return null;
		if ($frequent !== $most && ($other = self::grid($lines, $frequent)) !== null && self::outside($lines, $other) < self::outside($lines, $columns)) $columns = $other;
		$most = count($columns);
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
		// A line that overlaps a line of more cells vertically and has cells only in columns that line leaves empty is a part
		// of its row: a text over several lines centred on the row, or cells of one row set a little apart in height. It joins
		// the neighbour it overlaps most, unless that one joins another; cells of one column join in the order of the lines.
		$filled = static fn(array $row): array => array_merge([], ...array_column($row['cells'], 'columns'));
		$overlap = static fn(array $a, array $b): float => min($a['y1'], $b['y1']) - max($a['y0'], $b['y0']);
		$into = [];
		foreach ($rows as $index => $row) {
			$best = null;
			foreach ([$index - 1, $index + 1] as $other) {
				if (!isset($rows[$other]) || count($rows[$other]['cells']) <= count($row['cells']) || ($size = $overlap($row, $rows[$other])) <= 0
					|| array_intersect($filled($row), $filled($rows[$other]))) continue;
				if ($best === null || $size > $best[1]) $best = [$other, $size];
			}
			if ($best !== null) $into[$index] = $best[0];
		}
		$into = array_filter($into, static fn(int $target): bool => !isset($into[$target]));
		if ($into) {
			foreach ($into as $index => $target) foreach ($rows[$index]['cells'] as $part) {
				$rows[$target]['y0'] = min($rows[$target]['y0'], $rows[$index]['y0']);
				$rows[$target]['y1'] = max($rows[$target]['y1'], $rows[$index]['y1']);
				// A cell in the same column can only be one of another line joined before (the row leaves the column empty).
				foreach ($rows[$target]['cells'] as &$cell) if ($part['columns'] && $cell['columns'] === $part['columns']) {
					$upper = $cell['cell']['y0'] <= $part['cell']['y0'];
					$cell['cell'] = ['text' => $upper ? $cell['cell']['text'] . ' ' . $part['cell']['text'] : $part['cell']['text'] . ' ' . $cell['cell']['text'],
						'x0' => min($cell['cell']['x0'], $part['cell']['x0']), 'y0' => min($cell['cell']['y0'], $part['cell']['y0']), 'x1' => max($cell['cell']['x1'], $part['cell']['x1']),
						'y1' => max($cell['cell']['y1'], $part['cell']['y1']), 'stacked' => $cell['cell']['stacked'] || $part['cell']['stacked']];
					continue 2;
				}
				unset($cell);
				$rows[$target]['cells'][] = $part;
			}
			unset($cell);
			foreach ($into as $index => $target) unset($rows[$index]);
			$rows = array_values($rows);
			foreach ($rows as &$row) usort($row['cells'], static fn(array $a, array $b): int => $a['cell']['x0'] <=> $b['cell']['x0']);
			unset($row);
		}
		// Cells of one column in two lines that overlap vertically, one of them without a cell in the first column, stand
		// above each other (values of variants beside one name); overlapping lines of a text both start in the first.
		$named = static fn(array $row): bool => (bool)array_filter($row['cells'], static fn($cell) => in_array(0, $cell['columns'], true));
		for ($index = 1; $index < count($rows); $index++) {
			if ($named($rows[$index]) && $named($rows[$index - 1])) continue;
			foreach ($rows[$index]['cells'] as &$lower) foreach ($rows[$index - 1]['cells'] as &$upper) {
				if (!array_intersect($lower['columns'], $upper['columns']) || min($lower['cell']['y1'], $upper['cell']['y1']) <= max($lower['cell']['y0'], $upper['cell']['y0'])) continue;
				$lower['cell']['stacked'] = $upper['cell']['stacked'] = true;
			}
			unset($lower, $upper);
		}
		// The header: the lines above the first data line, one with a number in a column other than the first or with a
		// digit in its first cell; else the first line. Section titles above it, a dotted number and a text (such as
		// "3.2 | Verdichter") followed by no data line, are the first rows of the body, not part of the header.
		$data = static fn(array $row): bool => (bool)array_filter($row['cells'], static fn(array $cell): bool => count($cell['columns']) === 1
			&& (bool)preg_match($cell['columns'][0] > 0 ? '/^[-+−]?\d/u' : '/\d/u', $cell['cell']['text']));
		$section = static fn(array $row): bool => count($row['cells']) === 2 && preg_match('/^\d+(?:\.\d+)+\.?$/u', $row['cells'][0]['cell']['text']) && preg_match('/^\p{L}/u', $row['cells'][1]['cell']['text']);
		$lead = 0;
		while (isset($rows[$lead + 1]) && $section($rows[$lead]) && !$data($rows[$lead + 1])) $lead++;
		$header = $lead + 1;
		for ($index = $lead; $index < count($rows); $index++) if ($data($rows[$index])) { $header = $index; break; }
		// The last line of a head can hold the labels of the columns and the numbers that name the columns below a common
		// head (sizes under "Size / Quantity"): a first data line with a text without a digit in the first column, which
		// has no head so far, and numbers only under columns with a head, belongs to the head.
		if ($header > $lead && isset($rows[$header + 1])) {
			$titled = [];
			foreach (array_slice($rows, $lead, $header - $lead) as $row) foreach ($row['cells'] as $cell) foreach ($cell['columns'] as $column) $titled[$column] = true;
			$label = static fn(array $cell): bool => !preg_match('/\d/u', $cell['cell']['text']);
			$cells = $rows[$header]['cells'];
			if (!isset($titled[0]) && !array_filter($cells, static fn(array $cell): bool => count($cell['columns']) !== 1 || !$label($cell) && !isset($titled[$cell['columns'][0]]))
				&& array_filter($cells, static fn(array $cell): bool => $cell['columns'] === [0] && $label($cell))) $header++;
		}
		// A line of the header with only a text in the first column, below a line of several cells and as far from it as
		// from the line after it, is the title of a first section of rows (such as "Zubehör"), not a part of the header.
		$gap = static fn(array $upper, array $lower): float => $lower['y0'] - $upper['y1'];
		for ($index = $lead + 1; $index < $header; $index++) {
			$cells = $rows[$index]['cells'];
			if (count($cells) !== 1 || $cells[0]['columns'] !== [0] || count($rows[$index - 1]['cells']) < 2) continue;
			$height = $rows[$index]['y1'] - $rows[$index]['y0'];
			if ($gap($rows[$index - 1], $rows[$index]) > 0.5 * $height && $gap($rows[$index - 1], $rows[$index]) >= 0.8 * $gap($rows[$index], $rows[$index + 1])
				&& $height >= 0.9 * ($rows[$index - 1]['y1'] - $rows[$index - 1]['y0'])) { $header = $index; break; }
		}
		$levels = array_fill(0, $most, []);
		foreach (array_slice($rows, $lead, $header - $lead) as $row) foreach ($row['cells'] as $cell) {
			foreach ($cell['columns'] as $column) $levels[$column][] = $cell['cell']['text'];
		}
		$table = ['page' => $page, 'pages' => [$page], 'continued' => false, 'columns' => [], 'rows' => []];
		foreach ($columns as $index => $column) {
			$table['columns'][] = ['column' => $index, 'x0' => self::round($column['x0']), 'x1' => self::round($column['x1']), 'header' => $levels[$index], 'title' => implode(' ', $levels[$index])];
		}
		$body = array_merge(array_slice($rows, 0, $lead), array_slice($rows, $header));
		foreach ($body as $position => $row) {
			$cells = [];
			foreach ($row['cells'] as $cell) {
				$one = count($cell['columns']) === 1;
				$entry = ['column' => $one ? $cell['columns'][0] : null, 'text' => $cell['cell']['text'], 'page' => $page, 'box' => array_map([self::class, 'round'], [$cell['cell']['x0'], $cell['cell']['y0'], $cell['cell']['x1'], $cell['cell']['y1']]), 'state' => $one && !$cell['cell']['stacked'] ? 'ok' : 'unclear'];
				// Two cells in one column are one cell with a wider gap, e.g. a value and its unit; unclear unless beside each
				// other.
				$last = array_key_last($cells);
				if ($one && $last !== null && $cells[$last]['column'] === $entry['column']) {
					$box = $cells[$last]['box'];
					if ($entry['state'] !== 'ok' || !self::beside(['y0' => $box[1], 'y1' => $box[3]], $cell['cell'])) $cells[$last]['state'] = 'unclear';
					$cells[$last]['text'] .= ' ' . $entry['text'];
					$cells[$last]['box'] = [$cells[$last]['box'][0], min($cells[$last]['box'][1], $entry['box'][1]), $entry['box'][2], max($cells[$last]['box'][3], $entry['box'][3])];
				} else $cells[] = $entry;
			}
			// A line closer below a row than half its height and closer to it than to the next line, with words only below
			// texts of that row, aligned with them on the left or centred under them, and none in the first column, is the
			// next line of those cells (a description over two lines), not a row of its own. A line that starts with another
			// sign (a note such as "*=…"), stands nearer to the next row (the first line of a text centred on that row) or
			// starts beside the text above (a heading) stays a row.
			$previous = array_key_last($table['rows']);
			$above = $previous === null ? [] : array_column($table['rows'][$previous]['cells'], null, 'column');
			$text = static fn(array $cell): bool => $cell['state'] === 'ok' && $cell['column'] !== null && preg_match('/^\p{L}/u', $cell['text']);
			$distance = $previous === null ? null : $row['y0'] - $table['rows'][$previous]['y1'];
			if ($previous !== null && $distance < 0.5 * ($row['y1'] - $row['y0']) && (!isset($body[$position + 1]) || $distance < $body[$position + 1]['y0'] - $row['y1'])
				&& !array_filter($cells, static fn(array $cell): bool => !$text($cell) || $cell['column'] === 0 || !isset($above[$cell['column']]) || !$text($above[$cell['column']]) || !self::aligned($above[$cell['column']]['box'], $cell['box']))) {
				foreach ($table['rows'][$previous]['cells'] as &$upper) foreach ($cells as $lower) if ($upper['column'] === $lower['column']) {
					$upper['text'] .= ' ' . $lower['text'];
					$upper['box'] = [min($upper['box'][0], $lower['box'][0]), $upper['box'][1], max($upper['box'][2], $lower['box'][2]), $lower['box'][3]];
				}
				unset($upper);
				$table['rows'][$previous]['y1'] = self::round($row['y1']);
				continue;
			}
			$table['rows'][] = ['page' => $page, 'y0' => self::round($row['y0']), 'y1' => self::round($row['y1']), 'cells' => $cells];
		}
		return $table;
	}

	/** Whether two boxes (x0, y0, x1, y1 in points) start at the same place or share their centre, within 1.5 pt. */
	private static function aligned(array $upper, array $lower): bool
	{
		return abs($upper[0] - $lower[0]) <= 1.5 || abs($upper[0] + $upper[2] - $lower[0] - $lower[2]) <= 3.0;
	}

	/** The columns of the lines with $count cells, each over all of their cells in it; null when they do not line up. */
	private static function grid(array $lines, int $count): ?array
	{
		$columns = [];
		foreach ($lines as $line) {
			if (count($line['cells']) !== $count) continue;
			foreach ($line['cells'] as $index => $cell) {
				$columns[$index] = isset($columns[$index]) ? ['x0' => min($columns[$index]['x0'], $cell['x0']), 'x1' => max($columns[$index]['x1'], $cell['x1'])] : ['x0' => $cell['x0'], 'x1' => $cell['x1']];
			}
		}
		for ($index = 1; $index < $count; $index++) if ($columns[$index]['x0'] <= $columns[$index - 1]['x1']) return null;
		return $columns;
	}

	/** The cells of the lines that overlap none of the columns. */
	private static function outside(array $lines, array $columns): int
	{
		$outside = 0;
		foreach ($lines as $line) foreach ($line['cells'] as $cell) {
			if (!array_filter($columns, static fn($column) => min($cell['x1'], $column['x1']) - max($cell['x0'], $column['x0']) > 0)) $outside++;
		}
		return $outside;
	}

	/**
	 * The columns of lines as the ranges of their overlapping cells (of lines with two or more cells), left to right; null
	 * when two cells of one line fall into one range or fewer than two ranges remain.
	 */
	private static function ranges(array $lines): ?array
	{
		$cells = [];
		foreach ($lines as $number => $line) {
			if (count($line['cells']) >= 2) foreach ($line['cells'] as $cell) $cells[] = ['x0' => $cell['x0'], 'x1' => $cell['x1'], 'line' => $number];
		}
		usort($cells, static fn($a, $b) => $a['x0'] <=> $b['x0']);
		$ranges = [];
		foreach ($cells as $cell) {
			$range = array_key_last($ranges);
			if ($range === null || $cell['x0'] > $ranges[$range]['x1']) { $ranges[] = ['x0' => $cell['x0'], 'x1' => $cell['x1'], 'lines' => [$cell['line'] => true]]; continue; }
			if (isset($ranges[$range]['lines'][$cell['line']])) return null;
			$ranges[$range]['x1'] = max($ranges[$range]['x1'], $cell['x1']);
			$ranges[$range]['lines'][$cell['line']] = true;
		}
		return count($ranges) >= 2 ? array_map(static fn($range) => ['x0' => $range['x0'], 'x1' => $range['x1']], $ranges) : null;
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
		// A row below a section title of its table (heading()) names that title as its heading, across pages, until the next.
		foreach ($result as $index => &$table) {
			$table = ['table' => $index + 1] + $table;
			unset($table['page']);
			$heading = null;
			foreach ($table['rows'] as $number => &$row) {
				$row = ['row' => $number + 1] + $row;
				foreach ($row['cells'] as $place => &$cell) $cell = ['id' => 't' . ($index + 1) . '.r' . ($number + 1) . '.' . ($cell['column'] === null ? 'u' . $place : 'c' . $cell['column'])] + $cell;
				unset($cell);
				if (($title = self::heading($row['cells'])) !== null) $heading = ['text' => $title, 'page' => $row['page']];
				elseif ($heading !== null) $row['heading'] = $heading;
			}
			unset($row);
		}
		unset($table);
		return $result;
	}

	/**
	 * The section title a row is, as "number text" of at most 255 characters: two cells, a dotted number read clearly in
	 * the first column ("3.2", "1.1.1") and a text that starts with a letter; else null. A fact of the layout, no word list.
	 */
	private static function heading(array $cells): ?string
	{
		if (count($cells) !== 2 || $cells[0]['column'] !== 0 || $cells[0]['state'] !== 'ok' || !preg_match('/^\d+(?:\.\d+)+\.?$/u', $cells[0]['text'])
			|| $cells[1]['column'] === 0 || !preg_match('/^\p{L}/u', $cells[1]['text'])) return null;
		return mb_substr($cells[0]['text'] . ' ' . $cells[1]['text'], 0, 255);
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

	/**
	 * The different dates the lines of a page name directly after a word of VALIDITY (Y-m-d), in reading order; none when
	 * there are more than DATES. A numeric date after an English word whose day and month could be the other way round (US
	 * m/d) is dropped; a month without day ("Stand 04/2026") is no date.
	 */
	private static function dates(array $lines): array
	{
		self::$validity ??= self::validity();
		$english = array_flip(self::VALIDITY['en']);
		$dates = [];
		foreach ($lines as $line) {
			if (!preg_match_all(self::$validity, implode(' ', array_column($line['cells'], 'text')), $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL)) continue;
			foreach ($found as $match) {
				[$year, $month, $day] = match (true) {
					$match['y'] !== null => [(int)$match['y'], (int)$match['m'], (int)$match['d']],
					$match['iy'] !== null => [(int)$match['iy'], (int)$match['im'], (int)$match['id']],
					$match['ny'] !== null => [(int)$match['ny'], self::MONTHS[mb_strtolower($match['nm'])] ?? 0, (int)$match['nd']],
					default => [(int)$match['ey'], self::MONTHS[mb_strtolower($match['em'])] ?? 0, (int)$match['ed']],
				};
				if ($match['y'] !== null && $match['s'] !== '.' && isset($english[mb_strtolower((string)preg_replace('/\s+/u', ' ', $match['word']))]) && $day <= 12 && $day !== $month) continue;
				if ($year >= 1990 && $year <= 2099 && checkdate($month, $day, $year)) $dates[sprintf('%04d-%02d-%02d', $year, $month, $day)] = true;
			}
		}
		return count($dates) <= self::DATES ? array_keys($dates) : [];
	}

	/** The pattern of dates(), built once: a word of VALIDITY, at most a colon or an article, then the date. */
	private static function validity(): string
	{
		$alternatives = static function (array $texts): string {
			usort($texts, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
			return implode('|', array_map(static fn(string $text): string => str_replace(' ', '\s+', preg_quote($text, '/')), $texts));
		};
		$months = $alternatives(array_keys(self::MONTHS));
		return '/(?<![\p{L}\p{N}])(?<word>' . $alternatives(array_merge(...array_values(self::VALIDITY))) . ')\s*[:\x{2013}-]?\s*(?:(?:dem|den|the|il|lo|la|le|el|del|dal|du|de)\s+|l[\x{27}\x{2019}]\s*)?'
			. '(?:(?<d>\d{1,2})(?<s>[.\/-])(?<m>\d{1,2})\k<s>(?<y>\d{4})|(?<iy>\d{4})-(?<im>\d{2})-(?<id>\d{2})'
			. '|(?<nd>\d{1,2})(?:\.|\x{B0}|\x{BA}|er)?\s*(?:de\s+)?(?<nm>' . $months . ')\.?\s+(?:de\s+)?(?<ny>\d{4})|(?<em>' . $months . ')\s+(?<ed>\d{1,2})(?:st|nd|rd|th)?,?\s+(?<ey>\d{4}))(?![\p{L}\p{N}])/iu';
	}

	private static function round(float $value): float { return round($value, 2); }
}
