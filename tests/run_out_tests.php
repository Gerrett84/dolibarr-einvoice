<?php
/* Copyright (C) 2026 Gerrett84
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * Tests for the outgoing XML (no Dolibarr needed).
 * Run: php tests/run_out_tests.php [output dir]
 * With an output dir the generated invoices are written there for the KoSIT validator.
 */

error_reporting(E_ALL);
set_error_handler(function ($no, $str, $file, $line) {
	throw new ErrorException($str, 0, $no, $file, $line);
});

require __DIR__.'/../class/einvoiceparser.class.php';
require __DIR__.'/../class/einvoicexmlbuilder.class.php';
require __DIR__.'/../class/einvoicedetails.class.php';

$outdir = $argv[1] ?? '';
$fail = 0;
$n = 0;

/**
 * @param string $label    Label
 * @param mixed  $actual   Actual
 * @param mixed  $expected Expected
 * @return void
 */
function dom($xml)
{
	$d = new DOMDocument();
	$d->loadXML($xml, LIBXML_NONET);
	return $d;
}

function check($label, $actual, $expected)
{
	global $fail, $n;
	$n++;
	if ($actual !== $expected) {
		$fail++;
		echo "FAIL $label: expected ".var_export($expected, true).", got ".var_export($actual, true)."\n";
	} else {
		echo "ok   $label\n";
	}
}

/**
 * Totals and VAT breakdown from lines, like the exporter does with Dolibarr totals.
 *
 * @param array $d       Invoice
 * @param array $reasons Exemption reasons per category
 * @return array
 */
function finish(array $d, array $reasons = array())
{
	$groups = array();
	$sum = 0;
	foreach ($d['lines'] as $l) {
		$k = $l['vat_category'].'|'.$l['vat_rate'];
		if (!isset($groups[$k])) {
			$groups[$k] = array('category' => $l['vat_category'], 'rate' => $l['vat_rate'], 'basis' => 0, 'amount' => 0);
		}
		$groups[$k]['basis'] += $l['line_total'];
		$sum += $l['line_total'];
	}
	$tax = 0;
	foreach ($groups as $k => $g) {
		$groups[$k]['basis'] = round($g['basis'], 2);
		$groups[$k]['amount'] = round($g['basis'] * $g['rate'] / 100, 2);
		$tax += $groups[$k]['amount'];
		if (isset($reasons[$g['category']])) {
			$groups[$k]['exemption_reason'] = $reasons[$g['category']][0];
			$groups[$k]['exemption_code'] = $reasons[$g['category']][1];
		}
	}
	$d['vat'] = array_values($groups);
	$gross = round($sum + $tax, 2);
	$prepaid = $d['totals']['prepaid'] ?? 0;
	$d['totals'] = array('line_total' => round($sum, 2), 'tax_basis' => round($sum, 2), 'tax_total' => round($tax, 2),
		'grand_total' => $gross, 'prepaid' => $prepaid, 'due' => round($gross - $prepaid, 2));
	return $d;
}

$seller = array(
	'name' => 'SK Service – Stephan Muster', 'address1' => 'Musterweg 11', 'zip' => '48317', 'city' => 'Drensteinfurt', 'country' => 'DE',
	'email' => 'rechnung@example.com', 'tax_number' => '304/5113/4367', 'vat_id' => 'DE811234567',
	'contact_name' => 'Stephan Muster', 'contact_phone' => '+49 172 0000000', 'contact_email' => 'service@example.com',
);
$buyer = array(
	'id' => 'CU2510-00002', 'name' => 'Brandschutztechnik GmbH & Co. KG', 'address1' => 'Haus 9c', 'zip' => '48167', 'city' => 'Münster', 'country' => 'DE',
	'email' => 'buchhaltung@kunde.example', 'email_scheme' => 'EM', 'vat_id' => 'DE123456789',
);
$base = array(
	'profile' => 'xrechnung', 'type_code' => '380', 'number' => 'IN2611-0042', 'issue_date' => '2026-11-27', 'due_date' => '2026-12-11',
	'currency' => 'EUR', 'buyer_reference' => 'CU2510-00002', 'delivery_date' => '2026-11-20',
	'notes' => array(array('text' => 'Rechnung zum Serviceauftrag FI2611-0007')),
	'seller' => $seller, 'buyer' => $buyer,
	'ship_to' => array('name' => 'Objekt Schule Nord', 'address1' => 'Schulweg 3', 'zip' => '48165', 'city' => 'Münster', 'country' => 'DE'),
	'payment' => array('code' => '58', 'iban' => 'DE02120300000000202051', 'account_name' => 'Stephan Muster', 'remittance' => 'IN2611-0042'),
	'payment_terms' => '14 Tage netto',
	'totals' => array(),
);
$lines = array(
	array('id' => '1', 'seller_id' => '1001', 'name' => 'Arbeitszeit (je Stunde)', 'description' => 'Wartung Drehtür', 'qty' => 2.5, 'unit' => 'HUR',
		'net_price' => 65.0, 'line_total' => 162.5, 'vat_category' => 'S', 'vat_rate' => 19),
	array('id' => '2', 'seller_id' => '1010', 'name' => 'Wartungspauschale Feststellanlage', 'qty' => 34, 'unit' => 'C62',
		'gross_price' => 20.0, 'price_discount' => 2.0, 'net_price' => 18.0, 'line_total' => 612.0, 'vat_category' => 'S', 'vat_rate' => 19),
	array('id' => '3', 'seller_id' => '1005', 'name' => 'Anfahrt über 100 km', 'qty' => 123, 'unit' => 'KMT',
		'net_price' => 0.45, 'line_total' => 55.35, 'vat_category' => 'S', 'vat_rate' => 19),
);

$cases = array();

// 1. Standard, 19 %, discount, units, ship-to
$d = $base;
$d['lines'] = $lines;
$cases['01-standard'] = finish($d);

// 2. Mixed: reverse charge (§ 13b) next to 19 %
$d = $base;
$d['number'] = 'IN2611-0043';
$d['lines'] = $lines;
$d['lines'][] = array('id' => '4', 'seller_id' => '1020', 'name' => 'Montagepauschale', 'qty' => 1, 'unit' => 'C62',
	'net_price' => 480.0, 'line_total' => 480.0, 'vat_category' => 'AE', 'vat_rate' => 0);
$cases['02-reverse-charge'] = finish($d, array('AE' => array('Steuerschuldnerschaft des Leistungsempfängers', 'VATEX-EU-AE')));

// 3. Small business (§ 19 UStG), buyer without VAT id
$d = $base;
$d['number'] = 'IN2512-0001';
$d['buyer']['vat_id'] = '';
// Seller without VAT id: tax number as seller identifier (BT-29) satisfies BR-CO-26
$d['seller']['vat_id'] = '';
$d['seller']['id'] = '304/5113/4367';
$d['lines'] = array($lines[0]);
$d['lines'][0]['vat_category'] = 'E';
$d['lines'][0]['vat_rate'] = 0;
$cases['03-kleinunternehmer'] = finish($d, array('E' => array('Kein Ausweis von Umsatzsteuer, da Kleinunternehmer gemäß § 19 UStG', '')));

// 4. Credit note (381) with reference to the invoice
$d = $base;
$d['type_code'] = '381';
$d['number'] = 'AV2611-0001';
$d['lines'] = array($lines[0]);
$d['preceding'] = array(array('number' => 'IN2611-0042', 'date' => '2026-11-27'));
$cases['04-gutschrift'] = finish($d);

// 5. Corrected invoice (384)
$d = $base;
$d['type_code'] = '384';
$d['number'] = 'IN2611-0044';
$d['lines'] = $lines;
$d['preceding'] = array(array('number' => 'IN2611-0042', 'date' => '2026-11-27'));
$cases['05-korrektur'] = finish($d);

// 6. Public buyer with Leitweg-ID (electronic address scheme 0204), no ship-to
$d = $base;
$d['number'] = 'IN2611-0045';
$d['buyer_reference'] = '05515-12345-67';
$d['buyer']['email'] = '05515-12345-67';
$d['buyer']['email_scheme'] = '0204';
$d['buyer']['vat_id'] = '';
$d['buyer']['name'] = 'Stadt Musterstadt <Gebäudemanagement>';
$d['ship_to'] = null;
$d['order_reference'] = 'B-2026-118';
$d['lines'] = $lines;
$cases['06-oeffentlich'] = finish($d);

// 7. Rounding: many lines with odd prices
$d = $base;
$d['number'] = 'IN2611-0046';
$d['lines'] = array();
for ($i = 1; $i <= 25; $i++) {
	$price = 1.333 * $i;
	$qty = 3;
	$d['lines'][] = array('id' => (string) $i, 'name' => 'Teil '.$i, 'qty' => $qty, 'unit' => 'C62',
		'net_price' => $price, 'line_total' => round($qty * $price, 2), 'vat_category' => 'S', 'vat_rate' => 19);
}
// Dolibarr sums rounded line VAT, the breakdown may differ by a cent from basis * rate
$c = finish($d);
$lineVat = 0;
foreach ($d['lines'] as $l) {
	$lineVat += round($l['line_total'] * 0.19, 2);
}
$c['vat'][0]['amount'] = round($lineVat, 2);
$c['totals']['tax_total'] = round($lineVat, 2);
$c['totals']['grand_total'] = round($c['totals']['line_total'] + $lineVat, 2);
$c['totals']['due'] = $c['totals']['grand_total'];
$cases['07-rundung'] = $c;

// 8. Down payment invoice (326, BR-DE-17 has no 386), no date of supply yet
$d = $base;
$d['type_code'] = '326';
$d['number'] = 'IN2611-0047';
$d['delivery_date'] = '';
$d['ship_to'] = null;
$d['notes'] = array(array('text' => 'Anzahlungsrechnung'));
$d['lines'] = array(array('id' => '1', 'name' => 'Anzahlung 30 % auf Angebot PR2611-0003', 'qty' => 1, 'unit' => 'C62',
	'net_price' => 900.0, 'line_total' => 900.0, 'vat_category' => 'S', 'vat_rate' => 19));
$cases['08-anzahlung'] = finish($d);

// 9. Final invoice: deducted down payment as negative line with its VAT, referenced in BG-3
$d = $base;
$d['number'] = 'IN2612-0003';
$d['preceding'] = array(array('number' => 'IN2611-0047', 'date' => '2026-11-27'));
$d['lines'] = $lines;
$d['lines'][] = array('id' => '4', 'name' => 'Montage Drehtüranlage', 'qty' => 1, 'unit' => 'C62',
	'net_price' => 3000.0, 'line_total' => 3000.0, 'vat_category' => 'S', 'vat_rate' => 19);
$d['lines'][] = array('id' => '5', 'name' => 'Abzüglich Anzahlung IN2611-0047 vom 27.11.2026', 'qty' => -1, 'unit' => 'C62',
	'net_price' => 900.0, 'line_total' => -900.0, 'vat_category' => 'S', 'vat_rate' => 19);
$cases['09-schlussrechnung'] = finish($d);

// 10. Signed service report as supporting document (BG-24)
$d = $base;
$d['number'] = 'IN2612-0004';
$d['lines'] = $lines;
$d['attachments'] = array(array('id' => 'FI2611-0017', 'name' => 'Servicebericht FI2611-0017', 'filename' => 'FI2611-0017_signed.pdf',
	'mime' => 'application/pdf', 'content' => "%PDF-1.4\n%test\n%%EOF\n"));
$cases['10-servicebericht'] = finish($d);

$b = new EInvoiceXmlBuilder();
foreach ($cases as $name => $d) {
	$xml = $b->build($d);
	if ($outdir) {
		file_put_contents(rtrim($outdir, '/').'/'.$name.'.xml', $xml);
	}
	// Well-formed and read back by our own parser
	$dom = new DOMDocument();
	check("$name wellformed", $dom->loadXML($xml, LIBXML_NONET), true);
	$r = EInvoiceParser::analyze($xml, $name.'.xml', 'application/xml');
	check("$name kind", $r['kind'], 'einvoice');
	check("$name ref", $r['data']['invoice_ref'], $d['number']);
	check("$name total", round((float) $r['data']['total_ttc'], 2), round((float) $d['totals']['grand_total'], 2));
	$det = EInvoiceDetails::read($xml);
	check("$name details", $det['error'] ?? '', '');
	if (empty($det['error'])) {
		$msgs = EInvoiceDetails::check($det);
		check("$name arithmetic", $msgs, array());
		check("$name lines", count($det['lines']), count($d['lines']));
	}
}

// Attachment: one AdditionalReferencedDocument with the PDF as base64
$x = new DOMXPath(dom($b->build($cases['10-servicebericht'])));
$x->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
$att = $x->query('//ram:AdditionalReferencedDocument/ram:AttachmentBinaryObject');
check('attachment count', $att->length, 1);
check('attachment file', $att->length ? $att->item(0)->getAttribute('filename') : '', 'FI2611-0017_signed.pdf');
check('attachment content', $att->length ? substr(base64_decode($att->item(0)->textContent), 0, 8) : '', '%PDF-1.4');
check('attachment type', $x->evaluate('string(//ram:AdditionalReferencedDocument/ram:TypeCode)'), '916');

// ZUGFeRD: embed into a minimal PDF/A-3 shaped like TCPDF output, read back, embed again
require __DIR__.'/../class/einvoicepdf.class.php';
/**
 * @param bool $pdfa3 Mark as PDF/A-3
 * @return string
 */
function minipdf($pdfa3 = true)
{
	$xmp = "<?xpacket begin=\"\" id=\"W5M0MpCehiHzreSzNTczkc9d\"?>\n<x:xmpmeta xmlns:x=\"adobe:ns:meta/\">\n\t<rdf:RDF xmlns:rdf=\"http://www.w3.org/1999/02/22-rdf-syntax-ns#\">\n"
		."\t\t<rdf:Description rdf:about=\"\" xmlns:pdfaid=\"http://www.aiim.org/pdfa/ns/id/\"><pdfaid:part>".($pdfa3 ? 3 : 1)."</pdfaid:part><pdfaid:conformance>B</pdfaid:conformance></rdf:Description>\n"
		."\t\t<rdf:Description rdf:about=\"\" xmlns:pdfaExtension=\"http://www.aiim.org/pdfa/ns/extension/\" xmlns:pdfaSchema=\"http://www.aiim.org/pdfa/ns/schema#\" xmlns:pdfaProperty=\"http://www.aiim.org/pdfa/ns/property#\">\n"
		."\t\t\t<pdfaExtension:schemas>\n\t\t\t\t<rdf:Bag>\n\t\t\t\t</rdf:Bag>\n\t\t\t</pdfaExtension:schemas>\n\t\t</rdf:Description>\n\t</rdf:RDF>\n</x:xmpmeta>\n<?xpacket end=\"w\"?>";
	$objs = array(
		1 => '<< /Type /Pages /Kids [ 3 0 R ] /Count 1 >>',
		2 => "<< /Type /Metadata /Subtype /XML /Length ".strlen($xmp)." >> stream\n".$xmp."\nendstream",
		3 => '<< /Type /Page /Parent 1 0 R /MediaBox [0 0 595 842] >>',
		4 => '<< /Title (Test \(1\)) >>',
		5 => '<< /Type /Catalog /Version /1.7 /Pages 1 0 R /Names << >> /Metadata 2 0 R >>',
	);
	$out = "%PDF-1.7\n";
	$ofs = array();
	foreach ($objs as $n => $b) {
		$ofs[$n] = strlen($out);
		$out .= "$n 0 obj\n$b\nendobj\n";
	}
	$x = strlen($out);
	$out .= "xref\n0 6\n0000000000 65535 f \n";
	foreach ($ofs as $o) {
		$out .= sprintf('%010d', $o)." 00000 n \n";
	}
	return $out."trailer\n<< /Size 6 /Root 5 0 R /Info 4 0 R /ID [ <abc> <abc> ] >>\nstartxref\n$x\n%%EOF\n";
}
$xml1 = $b->build($cases['01-standard']);
$e = EInvoicePdf::embed(minipdf(), $xml1, array('time' => 1795000000));
check('zf embed', $e['error'], '');
check('zf original kept', strpos($e['pdf'], minipdf()), 0);
check('zf extract', EInvoicePdf::extract($e['pdf']), $xml1);
check('zf af', (bool) preg_match('#5 0 obj\n<< /Type /Catalog .*/EmbeddedFiles << /Names \[ \(factur-x.xml\) 6 0 R \] >>.* /AF \[ 6 0 R \] >>#', $e['pdf']), true);
check('zf xmp', substr_count($e['pdf'], '<fx:ConformanceLevel>EN 16931</fx:ConformanceLevel>'), 1);
check('zf prev', (bool) preg_match('#/Prev \d+ >>\nstartxref\n\d+\n%%EOF\n$#', $e['pdf']), true);
$parsed = EInvoiceParser::analyze($e['pdf'], 'zf.pdf', 'application/pdf');
check('zf parser', $parsed['kind'].' '.($parsed['data']['invoice_ref'] ?? ''), 'einvoice IN2611-0042');
// Again on the result (rebuild button): one schema, one property block, new XML wins
$xml2 = $b->build($cases['05-korrektur']);
$e2 = EInvoicePdf::embed($e['pdf'], $xml2);
check('zf re-embed', $e2['error'], '');
check('zf re-extract', EInvoicePdf::extract($e2['pdf']), $xml2);
$lastMeta = substr($e2['pdf'], strrpos($e2['pdf'], "2 0 obj\n"));
check('zf one schema', substr_count($lastMeta, 'Factur-X PDFA Extension Schema'), 1);
check('zf one fx block', substr_count($lastMeta, '<fx:DocumentType>'), 1);
// Signed service report as further attachment: own file spec (/Supplement), sorted name tree, both in /AF
$rep = "%PDF-1.4\n%service report\n%%EOF\n";
$e3 = EInvoicePdf::embed(minipdf(), $xml1, array('files' => array(array('name' => 'FI2611-0017_signed.pdf', 'content' => $rep, 'mime' => 'application/pdf', 'desc' => 'Servicebericht FI2611-0017'))));
check('zf files embed', $e3['error'], '');
check('zf files extract xml', EInvoicePdf::extract($e3['pdf']), $xml1);
check('zf files names', (bool) preg_match('#/EmbeddedFiles << /Names \[ \(FI2611-0017_signed.pdf\) 8 0 R \(factur-x.xml\) 6 0 R \] >>.* /AF \[ 8 0 R 6 0 R \] >>#', $e3['pdf']), true);
check('zf files supplement', (bool) preg_match('#8 0 obj\n<< /Type /Filespec /F \(FI2611-0017_signed.pdf\).*/AFRelationship /Supplement /EF << /F 9 0 R#', $e3['pdf']), true);
check('zf files stream', preg_match('#9 0 obj\n<< /Type /EmbeddedFile /Subtype /application\#2Fpdf /Filter /FlateDecode /Length (\d+)#', $e3['pdf'], $mm) ? gzuncompress(substr($e3['pdf'], strpos($e3['pdf'], "stream\n", strpos($e3['pdf'], "9 0 obj\n")) + 7, (int) $mm[1])) : '', $rep);
check('zf files size', (bool) preg_match('#/Size 10 /Root 5 0 R#', $e3['pdf']), true);
// XML for ZUGFeRD references the report without the binary
$dz = $cases['10-servicebericht'];
unset($dz['attachments'][0]['content']);
$xz = new DOMXPath(dom($b->build($dz)));
$xz->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
check('zf xml reference', $xz->evaluate('string(//ram:AdditionalReferencedDocument/ram:IssuerAssignedID)'), 'FI2611-0017');
check('zf xml no binary', $xz->query('//ram:AttachmentBinaryObject')->length, 0);
check('zf not pdfa3', EInvoicePdf::embed(minipdf(false), $xml1)['error'], 'the PDF is not PDF/A-3');
check('zf garbage', EInvoicePdf::embed('%PDF-1.4 nothing', $xml1)['error'], 'no startxref');

// Escaping and number format
check('esc', EInvoiceXmlBuilder::esc("A & B <c> \x01"), 'A &amp; B &lt;c&gt; ');
check('num 2', EInvoiceXmlBuilder::num(5, 2, 2), '5.00');
check('num qty', EInvoiceXmlBuilder::num(2.5, 4, 0), '2.5');
check('num price', EInvoiceXmlBuilder::num(1.3330000, 6, 2), '1.333');
check('num int qty', EInvoiceXmlBuilder::num(34, 4, 0), '34');
check('num neg zero', EInvoiceXmlBuilder::num(-0.001, 2, 2), '0.00');

echo "\n$n tests, $fail failed\n";
exit($fail ? 1 : 0);
