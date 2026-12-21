<?php

// UI5: realistic synthetic list data for the read-only page fixture (fixture_data=dense).
// Long names, addresses, e-mail addresses, numbers, notes and all document states; no real customer data.
// fixture_rows: number of rows (0 = empty list), fixture_records: total reported by COUNT queries (default: the rows).
// Query parameters or cookies of the same name, so AJAX list refreshes (search, page change) keep the data set.
if (PHP_SAPI !== 'cli' && !isset($adapter)) { http_response_code(404); exit; }

$adapter->dense = true;
$rowCount = max(0, min(100, (int)($_GET['fixture_rows'] ?? $_COOKIE['fixture_rows'] ?? 25)));
$adapter->records = max(0, (int)($_GET['fixture_records'] ?? $_COOKIE['fixture_records'] ?? $rowCount));
$names = [
	['Synthetische Kälte- und Klimatechnik Nordhausen GmbH & Co. KG', 'Niederlassung Süd – Technischer Einkauf'],
	['Beispiel AG', ''],
	['Fiktive Großküchen- und Gastronomieausstattung Rheinland-Pfalz e. K.', 'z. Hd. Frau Dr. Annemarie Musterfrau-Beispielhausen'],
	['Testkunde Müller', 'Hausverwaltung'],
	['Dummy Labs Ltd.', 'Procurement Department, Building C, Floor 4'],
];
$streets = ['Industriestraße 128a', 'Am Alten Güterbahnhof 7', 'Hauptstr. 1', 'Carl-Friedrich-Gauß-Allee 1024, Hinterhaus 3. OG', 'Musterweg 12'];
$cities = [['60314', 'Frankfurt am Main'], ['10115', 'Berlin'], ['67059', 'Ludwigshafen am Rhein'], ['01067', 'Dresden'], ['80331', 'München']];
$emails = ['einkauf.kaeltetechnik-niederlassung-sued@synthetische-beispielfirma.example', 'info@beispiel.example', '', 'buchhaltung@fiktive-grosskuechen-ausstattung.example', 'procurement@dummy-labs.example'];
$phones = ['+49 69 1234567-890', '030 1234567', '', '+49 (0) 621 98765-4321, +49 171 2345678', '089 555'];
$notes = ['', 'Rückruf vereinbart', "Liefertermin mit Bauleitung abstimmen.\nAnlieferung nur Mo–Fr 7–15 Uhr, Ansprechpartner vor Ort: Herr Beispiel (Mobil 0171 2345678). Kran wird bauseits gestellt.", '', 'Bitte Zahlungsziel 30 Tage beachten; Skonto 2 % bei Zahlung innerhalb von 10 Tagen.'];
$titles = ['Verflüssigungssatz mit drehzahlgeregeltem Verdichter für Kühlraum 4 (Tiefkühlung, R290)', 'Wartung', 'Ersatzteile Juni', 'Kälteanlage Supermarkt Neubau Ludwigshafen-Oggersheim – Bauabschnitt 2 inkl. Montage und Inbetriebnahme', 'Angebot'];
$states = ['100', '101', '102', '103', '104', '105', '106'];
$rows = static function (callable $row) use ($rowCount): array {
	$out = [];
	for ($i = 0; $i < $rowCount; $i++) $out[] = $row($i, 101 + $i);
	return $out;
};
$base = static fn(int $id): array => ['id' => $id, 'clientid' => 70, 'userid' => 42, 'parentid' => 0, 'deleted' => 0, 'created' => '2026-11-01 08:00:00', 'modified' => sprintf('2026-12-%02d 09:%02d:00', 1 + $id % 12, $id % 60), 'modifiedby' => 0, 'locked' => 0, 'lockedtime' => null, 'pinned' => (int)($id % 7 === 0)];

$adapter->rows['contact'] = $rows(static fn($i, $id) => $base($id) + ['contactid' => 10000 + $id, 'name1' => $names[$i % 5][0], 'name2' => $names[$i % 5][1], 'street' => $streets[$i % 5], 'postcode' => $cities[$i % 5][0], 'city' => $cities[$i % 5][1], 'country' => 'DE', 'phones' => $phones[$i % 5], 'emails' => $emails[$i % 5], 'internets' => '', 'notes' => $notes[$i % 5]]);
$adapter->rows['item'] = $rows(static fn($i, $id) => $base($id) + ['sku' => ['KM-ECO-2400-R290-3PH-400V-50HZ', 'A-1', 'ERS-2026-00042', 'VERFL-SATZ-HT-12KW', 'X'][$i % 5], 'title' => $titles[$i % 5], 'description' => '', 'price' => [12.5, 1234567.89, 0.99, 48250, 7][$i % 5], 'currency' => 'EUR', 'catid' => 0, 'quantity' => 3, 'uom' => 'Stk.']);
$document = static fn($i, $id, string $type) => $base($id) + [$type . 'id' => $i % 4 === 3 ? '' : 'D-2026-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT), $type . 'date' => sprintf('2026-11-%02d', 1 + $i % 28), 'title' => $titles[$i % 5], 'contactid' => 10000 + $id, 'billingname1' => $names[$i % 5][0], 'billingname2' => $names[$i % 5][1], 'billingstreet' => $streets[$i % 5], 'billingpostcode' => $cities[$i % 5][0], 'billingcity' => $cities[$i % 5][1], 'notes' => $notes[$i % 5], 'subtotal' => [840.34, 1037452.01, 0, 40546.22, 99][$i % 5], 'taxes' => 0, 'total' => [1000, 1234567.89, 0, 48250, 117.81][$i % 5], 'currency' => 'EUR', 'state' => $states[$i % 7], 'completed' => (int)($states[$i % 7] === '105'), 'cancelled' => (int)($states[$i % 7] === '106'), 'processid' => null];
foreach (['quote', 'salesorder', 'invoice', 'deliveryorder', 'creditnote', 'quoterequest', 'purchaseorder'] as $table) {
	$adapter->rows[$table] = $rows(static fn($i, $id) => $document($i, $id, $table));
}
// Process notes are kept as a running working record; every fifth process carries a long one (empty lines, indentation).
$processNote = "02.12. AB vom Lieferanten erhalten, Liefertermin KW 51 bestätigt.\n03.12. Anzahlung 30 % angefordert (RE 2026-00412).\n   – Zahlungseingang erwartet bis 10.12.\n05.12. Kunde ruft an: Anlieferung nur über Tor 3, Hof ist ab 14 Uhr gesperrt.\n\n08.12. Rückfrage Bauleitung: Kran wird doch nicht bauseits gestellt, Angebot für Kranstellung angefragt.\n09.12. Kranangebot liegt vor, an Kunden weitergeleitet.\n10.12. Anzahlung eingegangen.\n11.12. Monteur-Einsatz geplant: 2 Personen, 3 Tage ab 21.12.\n12.12. Material teilweise geliefert (Lieferschein LS-2026-000123456), Rest folgt.\n   – fehlend: 2 × Kugelhahn DN 25, 1 × Schauglas\n15.12. Lieferant meldet Verzögerung beim Schauglas, neuer Termin 18.12.\n16.12. Kunde informiert, Montagebeginn bleibt.\n17.12. Kranstellung beauftragt.\n18.12. Restlieferung eingegangen.\n19.12. Unterlagen für Inbetriebnahme vorbereitet.\n\n21.12. Montagebeginn.\n22.12. Druckprobe bestanden.\n23.12. Inbetriebnahme, Protokoll unterschrieben.\n27.12. Schlussrechnung erstellen.\n30.12. Wiedervorlage: Zahlungseingang prüfen.";
$adapter->rows['process'] = array_map(static fn($row) => $row + ['deliverystatus' => ['deliveryIsWaiting', 'partialDelivered', 'deliveryCompleted'][$row['id'] % 3], 'deliverydate' => '2026-12-18', 'paymentstatus' => ['waitingForPayment', 'prepaymentReceived', 'paymentCompleted'][$row['id'] % 3], 'paymentdate' => null], $rows(static fn($i, $id) => ($i % 5 === 3 ? ['notes' => $processNote] : []) + $document($i, $id, 'process')));
if (isset($processDefaults)) foreach ($adapter->rows['process'] as &$processRow) $processRow += $processDefaults;
unset($processRow);
$adapter->rows['task'] = $rows(static fn($i, $id) => $base($id) + ['title' => $titles[$i % 5], 'taskdate' => '2026-12-01', 'startdate' => '2026-12-01', 'duedate' => sprintf('2026-12-%02d', 2 + $i % 27), 'priority' => $i % 3, 'state' => $states[$i % 3], 'completed' => $i % 2, 'cancelled' => 0, 'responsible' => 42, 'notes' => $notes[$i % 5]]);
$adapter->rows['pricerule'] = $rows(static fn($i, $id) => $base($id) + ['title' => $titles[$i % 5], 'amount' => [5, 12.5, 1000, 0.5, 2][$i % 5], 'action' => ['bypercent', 'byfixed', 'topercent', 'tofixed', 'bypercent'][$i % 5], 'datefrom' => '2026-01-01', 'dateto' => $i % 2 ? null : '2026-12-31', 'priority' => $i % 10, 'itemcatid' => 0, 'contactcatid' => 0, 'activated' => $i % 4 ? 1 : 0, 'state' => '100', 'currency' => 'EUR', 'completed' => 0, 'cancelled' => 0]);
$stock = static fn($i, $id) => $base($id) + ['itemid' => 200 + $i, 'warehouseid' => 3 + $i % 2, 'sku' => ['KM-ECO-2400-R290-3PH-400V-50HZ', 'A-1', 'ERS-2026-00042'][$i % 3], 'itemtitle' => $titles[$i % 5], 'warehousecode' => 'WH-' . (3 + $i % 2), 'warehousetitle' => ['Hauptlager Frankfurt-Fechenheim, Halle B', 'Außenlager'][$i % 2],
	'quantity' => [10, 1250.5, 0, -3][$i % 4], 'reserved' => 2, 'available' => 8, 'incoming' => 3, 'forecastavailable' => 11, 'cost' => [12, 4500.75][$i % 2], 'stockvalue' => [120, 562593.75][$i % 2],
	'source' => 'ledger', 'module' => 'items', 'controller' => 'ledger', 'movementdate' => '2026-10-01', 'ledgerdate' => '2026-10-01', 'type' => 'inflow', 'movementtype' => ['inflow', 'outflow'][$i % 2], 'reason' => ['receipt', 'delivery', 'correction'][$i % 3],
	'signedquantity' => [10, -4][$i % 2], 'status' => 'booked', 'referencemodule' => '', 'referencetype' => '', 'referenceid' => 0, 'referencepositionid' => 0, 'externalnumber' => ['', 'LS-2026-000123456'][$i % 2], 'comment' => $notes[$i % 5]];
if ($stockArea) {
	$adapter->rows['itemstock'] = $adapter->rows['ledger'] = $adapter->rows['movement'] = $rows($stock);
}
$adapter->rows['shop'] = $rows(static fn($i, $id) => $base($id) + ['title' => $titles[$i % 5], 'url' => ['https://www.synthetische-kaeltetechnik-beispielshop.example/de/', 'https://shop.example'][$i % 2], 'logo' => 'logo.png', 'footer' => '', 'emailsender' => $emails[$i % 5], 'timezone' => 'Europe/Berlin', 'language' => 'de_DE', 'activated' => $i % 3 ? 1 : 0, 'state' => '100', 'completed' => 0, 'cancelled' => 0, 'currency' => 'EUR']);
$adapter->rows['country'] = $rows(static fn($i, $id) => $base($id) + ['code' => ['DE', 'AT', 'CH', 'LI', 'LU'][$i % 5], 'name' => ['Deutschland', 'Österreich', 'Schweiz', 'Liechtenstein (Fürstentum)', 'Luxemburg'][$i % 5]]);
