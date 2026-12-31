<?php
/* Copyright (C) 2026 Gerrett84
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       class/einvoiceexport.class.php
 * \ingroup    einvoice
 * \brief      Outgoing e-invoice: Dolibarr customer invoice -> XRechnung (CII)
 */

require_once __DIR__.'/einvoicexmlbuilder.class.php';
require_once __DIR__.'/einvoicedetails.class.php';
require_once __DIR__.'/einvoicepdf.class.php';
require_once __DIR__.'/../lib/einvoice.lib.php';

/**
 * Maps a customer invoice to EN 16931 data, checks the German XRechnung rules we can see
 * in advance and writes the XML next to the invoice PDF.
 */
class EInvoiceExport
{
	/** Extra fields on the third party */
	const FIELD_FORMAT = 'einvoice_format';
	const FIELD_LEITWEG = 'einvoice_leitweg';
	const FIELD_EMAIL = 'einvoice_email';
	const FIELD_REPORT = 'einvoice_report';

	/** Dolibarr unit code -> UN/ECE Rec 20 */
	const UNITS = array(
		'P' => 'C62', 'SET' => 'SET', 'H' => 'HUR', 'MI' => 'MIN', 'S' => 'SEC', 'D' => 'DAY', 'W' => 'WEE', 'MO' => 'MON', 'Y' => 'ANN',
		'M' => 'MTR', 'CM' => 'CMT', 'MM' => 'MMT', 'DM' => 'DMT', 'KM' => 'KMT', 'M2' => 'MTK', 'CM2' => 'CMK', 'M3' => 'MTQ',
		'L' => 'LTR', 'KG' => 'KGM', 'G' => 'GRM', 'MG' => 'MGM', 'T' => 'TNE', 'LS' => 'LS',
	);

	/** VAT categories allowed for 0 % lines */
	const ZERO_CATEGORIES = array('AE', 'E', 'Z', 'K', 'G', 'O');

	/**
	 * Format wanted by the customer: 'xrechnung', 'zugferd' or '' (none).
	 *
	 * @param Societe $soc Customer
	 * @return string
	 */
	public static function wantedFormat($soc)
	{
		$v = is_object($soc) && !empty($soc->array_options['options_'.self::FIELD_FORMAT]) ? $soc->array_options['options_'.self::FIELD_FORMAT] : '';
		if ($v === '' || $v === 'default') {
			$v = getDolGlobalString('EINVOICE_OUT_DEFAULT', 'zugferd');
		}
		return in_array($v, array('xrechnung', 'zugferd'), true) ? $v : '';
	}

	/**
	 * Path of the XML for an invoice. The dash keeps Dolibarr from taking it for the main document.
	 *
	 * @param Facture $f Invoice
	 * @return string
	 */
	public static function filePath($f)
	{
		global $conf;
		$ref = dol_sanitizeFileName($f->ref);
		$dir = !empty($conf->facture->multidir_output[$f->entity]) ? $conf->facture->multidir_output[$f->entity] : $conf->facture->dir_output;
		return $dir.'/'.$ref.'/'.$ref.'-xrechnung.xml';
	}

	/**
	 * Remove the XML of an invoice (after it was set back to draft).
	 *
	 * @param Facture $f Invoice
	 * @return void
	 */
	public static function deleteFile($f)
	{
		$path = self::filePath($f);
		if (is_file($path)) {
			require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
			dol_delete_file($path, 0, 0, 0, $f);
		}
	}

	/**
	 * Check and write the XRechnung.
	 *
	 * @param DoliDB  $db Database
	 * @param Facture $f  Invoice
	 * @return array{file:string,errors:string[],warnings:string[]}
	 */
	public static function generate($db, $f)
	{
		$out = self::buildXml($db, $f, 'xrechnung');
		$xml = $out['xml'];
		unset($out['xml']);
		$out['file'] = '';
		if ($out['errors']) {
			return $out;
		}

		$path = self::filePath($f);
		dol_mkdir(dirname($path));
		if (file_put_contents($path, $xml) === false) {
			$out['errors'][] = einvoice_t('EInvoiceOutErrWrite', 'Could not write %s', basename($path));
			return $out;
		}
		dolChmod($path);
		$out['file'] = $path;
		return $out;
	}

	/**
	 * Embed the invoice XML (EN 16931 profile) into the PDF of the invoice: ZUGFeRD / Factur-X.
	 * The PDF must have been written as PDF/A-3 (see the hook beforePDFCreation).
	 *
	 * @param DoliDB  $db  Database
	 * @param Facture $f   Invoice
	 * @param string  $pdf Path of the PDF
	 * @return array{file:string,errors:string[],warnings:string[]}
	 */
	public static function embedPdf($db, $f, $pdf)
	{
		$out = self::buildXml($db, $f, 'en16931');
		$xml = $out['xml'];
		unset($out['xml']);
		$out['file'] = '';
		if ($out['errors']) {
			return $out;
		}
		$content = is_file($pdf) ? file_get_contents($pdf) : false;
		if ($content === false) {
			$out['errors'][] = einvoice_t('EInvoiceOutErrNoPdf', 'The PDF of the invoice is missing.');
			return $out;
		}
		$r = EInvoicePdf::embed($content, $xml, array('level' => 'EN 16931'));
		if ($r['error'] !== '') {
			$out['errors'][] = einvoice_t('EInvoiceOutErrPdf', 'The XML could not be embedded into the PDF (%s).', $r['error']);
			return $out;
		}
		if (file_put_contents($pdf, $r['pdf']) === false) {
			$out['errors'][] = einvoice_t('EInvoiceOutErrWrite', 'Could not write %s', basename($pdf));
			return $out;
		}
		$out['file'] = $pdf;
		return $out;
	}

	/**
	 * Build and check the XML.
	 *
	 * @param DoliDB  $db      Database
	 * @param Facture $f       Invoice
	 * @param string  $profile 'xrechnung' or 'en16931'
	 * @return array{xml:string,errors:string[],warnings:string[]}
	 */
	private static function buildXml($db, $f, $profile)
	{
		$res = self::collect($db, $f, $profile);
		$out = array('xml' => '', 'errors' => $res['errors'], 'warnings' => $res['warnings']);
		if ($res['errors']) {
			return $out;
		}
		$builder = new EInvoiceXmlBuilder();
		$xml = $builder->build($res['data']);

		// Read our own output back as a last arithmetic check
		$det = EInvoiceDetails::read($xml);
		if (!empty($det['error'])) {
			$out['errors'][] = $det['error'];
			return $out;
		}
		foreach (EInvoiceDetails::check($det) as $p) {
			$out['errors'][] = einvoice_t('EInvoiceOutErrArithmetic', 'Totals do not add up: %s', $p);
		}
		if (!$out['errors']) {
			$out['xml'] = $xml;
		}
		return $out;
	}

	/**
	 * Collect EN 16931 data from a customer invoice.
	 *
	 * @param DoliDB  $db      Database
	 * @param Facture $f       Invoice
	 * @param string  $profile 'xrechnung' (German rules, buyer address required) or 'en16931' (ZUGFeRD)
	 * @return array{data:array,errors:string[],warnings:string[]}
	 */
	public static function collect($db, $f, $profile = 'xrechnung')
	{
		global $conf, $mysoc, $langs;

		$langs->loadLangs(array('main', 'bills', 'companies'));
		$err = array();
		$warn = array();

		if (empty($f->thirdparty)) {
			$f->fetch_thirdparty();
		}
		$soc = $f->thirdparty;
		if (empty($f->lines)) {
			$f->fetch_lines();
		}

		if ((int) $f->status < 1) {
			$err[] = einvoice_t('EInvoiceOutErrDraft', 'The invoice is still a draft.');
		}

		// Document type
		$sign = 1;
		$preceding = array();
		switch ((int) $f->type) {
			case 0:
				$type = '380';
				break;
			case 1:
				$type = '384';
				break;
			case 2:
				$type = '381';
				$sign = -1;
				break;
			case 3:
				// Down payment: XRechnung (BR-DE-17) has no 386, so partial invoice plus a note
				$type = '326';
				break;
			default:
				$type = '';
				$err[] = einvoice_t('EInvoiceOutErrType', 'This invoice type is not supported yet (situation invoice).');
		}
		if (in_array($type, array('381', '384')) && $f->fk_facture_source > 0) {
			$src = new Facture($db);
			if ($src->fetch($f->fk_facture_source) > 0) {
				$preceding[] = array('number' => $src->ref, 'date' => dol_print_date($src->date, '%Y-%m-%d'));
			}
		}
		if (in_array($type, array('381', '384')) && !$preceding) {
			$err[] = einvoice_t('EInvoiceOutErrNoSource', 'The invoice it corrects is missing.');
		}

		$currency = !empty($f->multicurrency_code) ? $f->multicurrency_code : $conf->currency;
		if ($currency !== $conf->currency) {
			$err[] = einvoice_t('EInvoiceOutErrCurrency', 'Foreign currency %s is not supported.', $currency);
		}

		// Seller
		$seller = self::seller($f, $err, $warn);

		// Buyer
		$leitweg = trim((string) ($soc->array_options['options_'.self::FIELD_LEITWEG] ?? ''));
		$buyerMail = trim((string) ($soc->array_options['options_'.self::FIELD_EMAIL] ?? ''));
		$billing = self::contact($db, $f, 'BILLING');
		if ($buyerMail === '') {
			$buyerMail = $billing && !empty($billing->email) ? $billing->email : (string) $soc->email;
		}
		$buyer = array(
			'id' => (string) $soc->code_client,
			'name' => (string) $soc->name,
			'legal_id' => (string) $soc->idprof3,
			'vat_id' => (string) $soc->tva_intra,
			'country' => (string) $soc->country_code,
		) + self::splitAddress($soc->address, $soc->zip, $soc->town);
		if ($leitweg !== '') {
			$buyer['email'] = $leitweg;
			$buyer['email_scheme'] = '0204';
		} elseif ($buyerMail !== '') {
			$buyer['email'] = $buyerMail;
			$buyer['email_scheme'] = 'EM';
		} elseif ($profile === 'xrechnung') {
			$err[] = einvoice_t('EInvoiceOutErrBuyerMail', 'Customer %s has neither an e-invoice address nor an email.', $soc->name);
		}
		if ($billing) {
			$buyer['contact_name'] = trim($billing->getFullName($langs));
			$buyer['contact_phone'] = (string) ($billing->phone_pro ?: $billing->phone_mobile);
			$buyer['contact_email'] = (string) $billing->email;
		}
		if ($buyer['zip'] === '' || $buyer['city'] === '') {
			$err[] = einvoice_t('EInvoiceOutErrBuyerAddress', 'Postcode and city of the customer are missing.');
		}
		if ($buyer['country'] === '') {
			$err[] = einvoice_t('EInvoiceOutErrBuyerCountry', 'Country of the customer is missing.');
		}

		$buyerRef = $leitweg !== '' ? $leitweg : ((string) $f->ref_client !== '' ? (string) $f->ref_client : (string) $soc->code_client);
		if ($buyerRef === '') {
			$buyerRef = (string) $soc->name;
		}

		// Ship to: object address (Equipment Manager) or shipping contact
		$shipTo = null;
		$obj = self::contact($db, $f, 'OBJ');
		if (!$obj) {
			$obj = self::contact($db, $f, 'SHIPPING');
		}
		if ($obj && trim((string) $obj->town) !== '') {
			$name = trim((string) ($obj->socname ?? ''));
			$person = trim($obj->getFullName($langs));
			$shipTo = array(
				'name' => $person !== '' ? $person : ($name !== '' ? $name : (string) $soc->name),
				'country' => (string) ($obj->country_code ?: $soc->country_code),
			) + self::splitAddress($obj->address, $obj->zip, $obj->town);
		}

		// Lines
		$lines = array();
		$vatGroups = array();
		$sumLines = 0.0;
		$zeroDefault = getDolGlobalString('EINVOICE_OUT_ZERO_VAT');
		$units = self::unitCodes($db);
		$n = 0;
		foreach ($f->lines as $l) {
			if ((int) $l->product_type === 9 || (int) $l->special_code === 3) {
				continue; // titles, subtotals, options
			}
			$n++;
			$text = self::plain((string) $l->desc);
			$name = '';
			if (!empty($l->fk_product)) {
				$name = (string) ($l->product_label ?: $l->label);
			}
			if (preg_match('/^\((DEPOSIT|CREDIT_NOTE|EXCESS RECEIVED|EXCESS PAID)\)/', (string) $l->desc, $m)) {
				$map = array('DEPOSIT' => 'Deposit', 'CREDIT_NOTE' => 'CreditNote', 'EXCESS RECEIVED' => 'ExcessReceived', 'EXCESS PAID' => 'ExcessPaid');
				$name = $langs->transnoentitiesnoconv($map[$m[1]]);
				$text = '';
				// Deducted down payment or credit note: name it and reference it (BG-3)
				$src = self::discountSource($db, $l);
				if ($src) {
					$name = einvoice_t($m[1] === 'DEPOSIT' ? 'EInvoiceOutDeducted' : 'EInvoiceOutDeductedCredit', 'Less down payment %s of %s', $src['number'], $src['shown']);
					$preceding[$src['number']] = array('number' => $src['number'], 'date' => $src['date']);
				}
			}
			if ($name === '') {
				$first = trim(strtok($text, "\n"));
				$name = $first !== '' ? $first : (string) $l->ref;
				$text = trim(substr($text, strlen($first)));
			}
			if ($name === '') {
				$name = '-';
			}
			if ($text === $name) {
				$text = '';
			}

			$rate = (float) $l->tva_tx;
			$category = 'S';
			if ($rate == 0) {
				$category = self::zeroCategory((string) $l->vat_src_code, $zeroDefault);
				if ($category === '') {
					$err[] = einvoice_t('EInvoiceOutErrZeroVat', 'Line %s has 0 %% VAT without a reason. Set the VAT category for 0 %% in the module settings.', $n);
					$category = 'Z';
				}
			}

			$total = $sign * (float) $l->total_ht;
			$qty = (float) $l->qty;
			$gross = $sign * (float) $l->subprice;
			$remise = (float) $l->remise_percent;
			$net = $remise ? $gross * (1 - $remise / 100) : $gross;
			if ($net < 0 || ($net == 0 && $total < 0)) {
				$gross = -$gross;
				$net = -$net;
				$qty = -$qty;
			}
			$line = array(
				'id' => (string) $n,
				'seller_id' => (string) ($l->product_ref ?? $l->ref ?? ''),
				'name' => dol_trunc($name, 250, 'right', 'UTF-8', 1),
				'description' => $text,
				'qty' => $qty,
				'unit' => isset($units[(int) $l->fk_unit]) ? $units[(int) $l->fk_unit] : 'C62',
				'net_price' => round($net, 6),
				'line_total' => round($total, 2),
				'vat_category' => $category,
				'vat_rate' => $rate,
			);
			if ($remise) {
				$line['gross_price'] = round($gross, 6);
				$line['price_discount'] = round($gross - $net, 6);
			}
			if (!empty($l->date_start) && !empty($l->date_end)) {
				$line['period'] = array('start' => dol_print_date($l->date_start, '%Y-%m-%d'), 'end' => dol_print_date($l->date_end, '%Y-%m-%d'));
			}
			$lines[] = $line;
			$sumLines += $line['line_total'];

			$k = $category.'|'.$rate;
			if (!isset($vatGroups[$k])) {
				$vatGroups[$k] = array('category' => $category, 'rate' => $rate, 'basis' => 0.0, 'amount' => 0.0);
			}
			$vatGroups[$k]['basis'] += $line['line_total'];
			$vatGroups[$k]['amount'] += $sign * (float) $l->total_tva;
		}
		if (!$lines) {
			$err[] = einvoice_t('EInvoiceOutErrNoLines', 'The invoice has no lines.');
		}

		$vat = array();
		foreach ($vatGroups as $g) {
			$g['basis'] = round($g['basis'], 2);
			$g['amount'] = round($g['amount'], 2);
			$reason = self::exemption($g['category']);
			if ($reason) {
				$g['exemption_reason'] = $reason[0];
				$g['exemption_code'] = $reason[1];
			}
			$vat[] = $g;
		}

		$net = round($sign * (float) $f->total_ht, 2);
		$tax = round($sign * (float) $f->total_tva, 2);
		$gross = round($sign * (float) $f->total_ttc, 2);
		if ($lines && abs($sumLines - $net) > 0.011) {
			$err[] = einvoice_t('EInvoiceOutErrSum', 'Sum of lines %s differs from the invoice net amount %s.', einvoice_amount($sumLines), einvoice_amount($net));
		}

		// Delivery date: service order dates, else invoice date
		$delivery = '';
		$period = null;
		list($from, $to) = self::serviceDates($db, $f);
		if ($from !== '') {
			if ($from === $to) {
				$delivery = $from;
			} else {
				$period = array('start' => $from, 'end' => $to);
			}
		} elseif (!empty($f->date_pointoftax)) {
			$delivery = dol_print_date($f->date_pointoftax, '%Y-%m-%d');
		} elseif ($type === '326') {
			// Down payment before the work: no date of supply yet
		} else {
			$delivery = dol_print_date($f->date, '%Y-%m-%d');
			$warn[] = einvoice_t('EInvoiceOutWarnDelivery', 'No service order linked: the invoice date is used as date of supply.');
		}

		// Payment
		$payment = array('remittance' => (string) $f->ref);
		switch ((string) $f->mode_reglement_code) {
			case 'VIR':
				$payment['code'] = '58';
				$acc = self::bankAccount($db, $f);
				if (!$acc || trim((string) $acc->iban) === '') {
					$err[] = einvoice_t('EInvoiceOutErrIban', 'Bank transfer needs a bank account with IBAN on the invoice.');
				} else {
					$payment['iban'] = (string) $acc->iban;
					$payment['bic'] = (string) $acc->bic;
					$payment['account_name'] = (string) ($acc->owner_name ?? $acc->proprio ?? '');
				}
				break;
			case 'LIQ':
				$payment['code'] = '10';
				break;
			case 'CHQ':
				$payment['code'] = '20';
				break;
			case '':
				$err[] = einvoice_t('EInvoiceOutErrPayment', 'The payment method is missing.');
				break;
			default:
				$err[] = einvoice_t('EInvoiceOutErrPaymentType', 'Payment method %s is not supported yet, please use bank transfer.', $f->mode_reglement_code);
		}
		$terms = '';
		if (!empty($f->cond_reglement_code)) {
			$key = 'PaymentCondition'.$f->cond_reglement_code;
			$terms = $langs->transnoentitiesnoconv($key) !== $key ? $langs->transnoentitiesnoconv($key) : (string) $f->cond_reglement_doc;
		}
		$due = !empty($f->date_lim_reglement) ? dol_print_date($f->date_lim_reglement, '%Y-%m-%d') : '';
		if ($sign > 0 && $gross > 0 && $due === '' && $terms === '') {
			$err[] = einvoice_t('EInvoiceOutErrTerms', 'Payment terms or due date are missing.');
		}

		$notes = array();
		if ($type === '326') {
			$notes[] = array('text' => einvoice_t('EInvoiceOutNoteDeposit', 'Down payment invoice'));
		}
		$public = self::plain((string) $f->note_public);
		if ($public !== '') {
			$notes[] = array('text' => $public);
		}
		// Free text printed at the bottom of every invoice PDF (e.g. § 48b EStG exemption certificate)
		$free = getDolGlobalString('INVOICE_FREE_TEXT');
		if (trim($free) !== '') {
			require_once DOL_DOCUMENT_ROOT.'/core/lib/pdf.lib.php';
			$subst = pdf_getSubstitutionArray($langs, null, $f);
			complete_substitutions_array($subst, $langs, $f);
			$free = self::plain(make_substitutions($free, $subst, $langs));
			if ($free !== '' && $free !== $public) {
				$notes[] = array('text' => $free);
			}
		}

		// Public buyers (Leitweg-ID) get the XML through a portal, not by mail: the signed
		// service report goes into the XML as supporting document (BG-24) for them only
		$attachments = array();
		if ($profile === 'xrechnung' && $leitweg !== '' && self::wantsReport($soc)) {
			$size = 0;
			foreach (self::signedReports($db, $f) as $rep) {
				$content = (string) file_get_contents($rep['path']);
				$size += strlen($content);
				$attachments[] = array('id' => $rep['ref'], 'name' => einvoice_t('EInvoiceOutReportName', 'Service report %s', $rep['ref']),
					'filename' => $rep['file'], 'mime' => 'application/pdf', 'content' => $content);
			}
			if ($size > 10 * 1024 * 1024) {
				$warn[] = einvoice_t('EInvoiceOutWarnReportSize', 'The attached service reports are larger than 10 MB, some portals refuse such e-invoices.');
			}
		}

		// Already paid (BT-113): the XML of a file created after the payment says the same as
		// the PDF page. Credit notes and down payments applied as payment count as well.
		$prepaid = 0.0;
		if ($sign > 0 && $gross > 0) {
			$paid = (float) $f->getSommePaiement() + (float) $f->getSumCreditNotesUsed() + (float) $f->getSumDepositsUsed();
			$prepaid = round(max(0, min($paid, $gross)), 2);
		}

		$data = array(
			'profile' => $profile,
			'type_code' => $type,
			'number' => (string) $f->ref,
			'issue_date' => dol_print_date($f->date, '%Y-%m-%d'),
			'due_date' => $due,
			'currency' => $currency,
			'notes' => $notes,
			'buyer_reference' => $buyerRef,
			'order_reference' => (string) $f->ref_client,
			'preceding' => array_values($preceding),
			'attachments' => $attachments,
			'delivery_date' => $delivery,
			'period' => $period,
			'seller' => $seller,
			'buyer' => $buyer,
			'ship_to' => $shipTo,
			'payment' => $payment,
			'payment_terms' => $terms,
			'lines' => $lines,
			'vat' => $vat,
			'totals' => array('line_total' => round($sumLines, 2), 'tax_basis' => round($sumLines, 2), 'tax_total' => $tax,
				'grand_total' => $gross, 'prepaid' => $prepaid, 'due' => round($gross - $prepaid, 2)),
		);
		return array('data' => $data, 'errors' => array_values(array_unique($err)), 'warnings' => $warn);
	}

	/**
	 * Invoice a discount line comes from (deducted down payment or credit note).
	 *
	 * @param DoliDB       $db Database
	 * @param FactureLigne $l  Line
	 * @return array|null number, date (ISO) and shown (local format)
	 */
	private static function discountSource($db, $l)
	{
		if (empty($l->fk_remise_except)) {
			return null;
		}
		require_once DOL_DOCUMENT_ROOT.'/core/class/discount.class.php';
		$d = new DiscountAbsolute($db);
		if ($d->fetch((int) $l->fk_remise_except) <= 0 || empty($d->fk_facture_source)) {
			return null;
		}
		$src = new Facture($db);
		if ($src->fetch((int) $d->fk_facture_source) <= 0) {
			return null;
		}
		return array('number' => (string) $src->ref, 'date' => dol_print_date($src->date, '%Y-%m-%d'), 'shown' => dol_print_date($src->date, 'day'));
	}

	/**
	 * Seller from the company setup.
	 *
	 * @param Facture  $f    Invoice
	 * @param string[] $err  Errors
	 * @param string[] $warn Warnings
	 * @return array
	 */
	private static function seller($f, &$err, &$warn)
	{
		global $mysoc, $db, $langs;

		$vatId = (string) $mysoc->tva_intra;
		$taxNo = (string) $mysoc->idprof1;
		$legal = trim((string) $mysoc->idprof3);
		$email = getDolGlobalString('EINVOICE_OUT_EMAIL', (string) $mysoc->email);

		$contact = '';
		if (!empty($f->fk_user_author)) {
			$u = new User($db);
			if ($u->fetch($f->fk_user_author) > 0) {
				$contact = trim($u->getFullName($langs));
			}
		}
		if ($contact === '') {
			$contact = (string) $mysoc->name;
		}

		$seller = array(
			'name' => (string) $mysoc->name,
			'legal_id' => $legal,
			'vat_id' => $vatId,
			'tax_number' => $taxNo,
			'country' => (string) $mysoc->country_code,
			'email' => $email,
			'contact_name' => $contact,
			'contact_phone' => (string) $mysoc->phone,
			'contact_email' => (string) $mysoc->email,
		) + self::splitAddress($mysoc->address, $mysoc->zip, $mysoc->town);

		if ($vatId === '' && $taxNo === '') {
			$err[] = einvoice_t('EInvoiceOutErrSellerTax', 'Company setup: VAT ID or tax number is missing.');
		}
		if ($vatId === '' && $legal === '') {
			// BR-CO-26: the seller must be identifiable, the tax number serves as identifier
			$seller['id'] = $taxNo;
			if ((string) $mysoc->tva_assuj !== '0') {
				$warn[] = einvoice_t('EInvoiceOutWarnNoVatId', 'Company has no VAT ID: the tax number is used as seller identifier. A VAT ID is recommended.');
			}
		}
		if ($seller['zip'] === '' || $seller['city'] === '') {
			$err[] = einvoice_t('EInvoiceOutErrSellerAddress', 'Company setup: postcode and city are missing.');
		}
		if ($seller['contact_phone'] === '') {
			$err[] = einvoice_t('EInvoiceOutErrSellerPhone', 'Company setup: phone number is missing (required by XRechnung).');
		}
		if ($seller['contact_email'] === '' || $email === '') {
			$err[] = einvoice_t('EInvoiceOutErrSellerMail', 'Company setup: email is missing (required by XRechnung).');
		}
		return $seller;
	}

	/**
	 * VAT category for a 0 % line: from the VAT code of the line, else the module setting.
	 * Companies not subject to VAT (§ 19 UStG) always use E.
	 *
	 * @param string $code    VAT code of the line (vat_src_code)
	 * @param string $default Module setting
	 * @return string Category or '' (unknown)
	 */
	public static function zeroCategory($code, $default)
	{
		global $mysoc;
		if (is_object($mysoc) && isset($mysoc->tva_assuj) && (string) $mysoc->tva_assuj === '0') {
			return 'E';
		}
		$code = strtoupper(trim($code));
		if (in_array($code, self::ZERO_CATEGORIES, true)) {
			return $code;
		}
		return in_array($default, self::ZERO_CATEGORIES, true) ? $default : '';
	}

	/**
	 * Exemption reason text and code for a VAT category.
	 *
	 * @param string $category Category
	 * @return array{0:string,1:string}|null
	 */
	public static function exemption($category)
	{
		$own = trim(getDolGlobalString('EINVOICE_OUT_REASON_'.$category));
		$r = self::defaultExemption($category);
		if ($r && $own !== '') {
			$r[0] = $own;
		}
		return $r;
	}

	/**
	 * Exemption reasons to print on the PDF of an invoice, proposal or order: one text per
	 * 0 % category used by its lines (e.g. § 13b). Same texts as in the e-invoice.
	 * Nothing for small businesses (§ 19 is in the free text) and when switched off.
	 *
	 * @param object $doc Invoice, proposal or order with lines
	 * @return string[]
	 */
	public static function pdfReasons($doc)
	{
		global $mysoc;
		if (!getDolGlobalInt('EINVOICE_OUT_PDF_REASON', 1) || empty($doc->lines) || !is_array($doc->lines)
			|| (is_object($mysoc) && isset($mysoc->tva_assuj) && (string) $mysoc->tva_assuj === '0')) {
			return array();
		}
		$default = getDolGlobalString('EINVOICE_OUT_ZERO_VAT');
		$out = array();
		foreach ($doc->lines as $l) {
			if ((int) $l->product_type === 9 || (int) $l->special_code === 3 || (float) $l->tva_tx != 0
				|| preg_match('/^\((DEPOSIT|CREDIT_NOTE|EXCESS RECEIVED|EXCESS PAID)\)/', (string) $l->desc)) {
				continue;
			}
			$cat = self::zeroCategory((string) ($l->vat_src_code ?? ''), $default);
			$r = $cat !== '' ? self::exemption($cat) : null;
			if ($r && $r[0] !== '') {
				$out[$cat] = $r[0];
			}
		}
		return array_values($out);
	}

	/**
	 * Attach the signed service report? Customer setting, else the module setting (default off).
	 *
	 * @param Societe|null $soc Customer
	 * @return bool
	 */
	public static function wantsReport($soc)
	{
		$v = is_object($soc) ? (string) ($soc->array_options['options_'.self::FIELD_REPORT] ?? '') : '';
		if ($v === 'yes' || $v === 'no') {
			return $v === 'yes';
		}
		return (bool) getDolGlobalInt('EINVOICE_OUT_REPORT', 0);
	}

	/**
	 * Signed service reports (<ref>_signed.pdf) of the interventions linked to an invoice.
	 * Unsigned reports and defect reports (_maengel.pdf) are never taken.
	 *
	 * @param DoliDB  $db Database
	 * @param Facture $f  Invoice
	 * @return array<int,array{ref:string,file:string,path:string}>
	 */
	public static function signedReports($db, $f)
	{
		global $conf;
		$out = array();
		if (empty($f->id) || !isModEnabled('ficheinter')) {
			return $out;
		}
		$sql = "SELECT fi.ref, fi.entity FROM ".MAIN_DB_PREFIX."element_element AS e";
		$sql .= " JOIN ".MAIN_DB_PREFIX."fichinter AS fi ON (e.sourcetype = 'fichinter' AND fi.rowid = e.fk_source AND e.targettype = 'facture' AND e.fk_target = ".((int) $f->id).")";
		$sql .= " OR (e.targettype = 'fichinter' AND fi.rowid = e.fk_target AND e.sourcetype = 'facture' AND e.fk_source = ".((int) $f->id).")";
		$sql .= " ORDER BY fi.ref";
		$res = $db->query($sql);
		while ($res && ($o = $db->fetch_object($res))) {
			$ref = dol_sanitizeFileName((string) $o->ref);
			$dir = $conf->ficheinter->multidir_output[(int) $o->entity] ?? $conf->ficheinter->dir_output;
			$file = $ref.'_signed.pdf';
			$path = $dir.'/'.$ref.'/'.$file;
			if ($ref !== '' && !isset($out[$ref]) && is_file($path)) {
				$out[$ref] = array('ref' => (string) $o->ref, 'file' => $file, 'path' => $path);
			}
		}
		return array_values($out);
	}

	/**
	 * Built-in exemption reason text and code for a VAT category.
	 *
	 * @param string $category Category
	 * @return array{0:string,1:string}|null
	 */
	public static function defaultExemption($category)
	{
		switch ($category) {
			case 'AE':
				return array(einvoice_t('EInvoiceOutReasonAE', 'Reverse charge'), 'VATEX-EU-AE');
			case 'E':
				return array(einvoice_t('EInvoiceOutReasonE', 'No VAT according to small business regulation'), '');
			case 'K':
				return array(einvoice_t('EInvoiceOutReasonK', 'Intra-community supply'), 'VATEX-EU-IC');
			case 'G':
				return array(einvoice_t('EInvoiceOutReasonG', 'Export outside the EU'), 'VATEX-EU-G');
			case 'O':
				return array(einvoice_t('EInvoiceOutReasonO', 'Not subject to VAT'), 'VATEX-EU-O');
		}
		return null;
	}

	/**
	 * Address lines.
	 *
	 * @param string $address Street (may be multi-line)
	 * @param string $zip     Postcode
	 * @param string $town    City
	 * @return array{address1:string,address2:string,zip:string,city:string}
	 */
	public static function splitAddress($address, $zip, $town)
	{
		$parts = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) $address)), 'strlen'));
		return array(
			'address1' => $parts[0] ?? '',
			'address2' => implode(', ', array_slice($parts, 1)),
			'zip' => trim((string) $zip),
			'city' => trim((string) $town),
		);
	}

	/**
	 * Plain text from Dolibarr rich text.
	 *
	 * @param string $s Text or HTML
	 * @return string
	 */
	public static function plain($s)
	{
		if (function_exists('dol_textishtml') && dol_textishtml($s)) {
			$s = preg_replace('/<br\s*\/?>|<\/p>|<\/li>|<\/div>/i', "\n", $s);
			$s = preg_replace('/<li[^>]*>/i', '- ', $s);
			$s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		}
		$s = str_replace("\xC2\xA0", ' ', $s);
		$s = preg_replace("/[ \t]+/", ' ', $s);
		$s = preg_replace("/ *\n */", "\n", $s);
		return trim(preg_replace("/\n{2,}/", "\n", $s));
	}

	/**
	 * First contact of a type on the invoice.
	 *
	 * @param DoliDB  $db   Database
	 * @param Facture $f    Invoice
	 * @param string  $code Contact type code
	 * @return Contact|null
	 */
	private static function contact($db, $f, $code)
	{
		$ids = $f->getIdContact('external', $code);
		if (empty($ids)) {
			return null;
		}
		require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
		$c = new Contact($db);
		if ($c->fetch((int) $ids[0]) <= 0) {
			return null;
		}
		return $c;
	}

	/**
	 * Earliest and latest date of the linked service orders (Y-m-d, '' if none).
	 *
	 * @param DoliDB  $db Database
	 * @param Facture $f  Invoice
	 * @return array{0:string,1:string}
	 */
	private static function serviceDates($db, $f)
	{
		$sql = "SELECT MIN(COALESCE(d.date, fi.dateo)) AS dfrom, MAX(COALESCE(d.date, fi.datee, fi.dateo)) AS dto";
		$sql .= " FROM ".MAIN_DB_PREFIX."element_element AS e";
		$sql .= " JOIN ".MAIN_DB_PREFIX."fichinter AS fi ON fi.rowid = e.fk_source";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."fichinterdet AS d ON d.fk_fichinter = fi.rowid";
		$sql .= " WHERE e.sourcetype = 'fichinter' AND e.targettype = 'facture' AND e.fk_target = ".((int) $f->id);
		$res = $db->query($sql);
		if (!$res) {
			return array('', '');
		}
		$o = $db->fetch_object($res);
		if (!$o || empty($o->dfrom)) {
			return array('', '');
		}
		return array(substr($o->dfrom, 0, 10), substr($o->dto ?: $o->dfrom, 0, 10));
	}

	/**
	 * Bank account of the invoice, else the default one.
	 *
	 * @param DoliDB  $db Database
	 * @param Facture $f  Invoice
	 * @return Account|null
	 */
	private static function bankAccount($db, $f)
	{
		$id = (int) ($f->fk_account > 0 ? $f->fk_account : getDolGlobalInt('FACTURE_RIB_NUMBER'));
		if ($id <= 0) {
			return null;
		}
		require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
		$a = new Account($db);
		return $a->fetch($id) > 0 ? $a : null;
	}

	/**
	 * Map unit ids to UN/ECE codes.
	 *
	 * @param DoliDB $db Database
	 * @return array<int,string>
	 */
	private static function unitCodes($db)
	{
		$map = array();
		$res = $db->query("SELECT rowid, code FROM ".MAIN_DB_PREFIX."c_units");
		while ($res && ($o = $db->fetch_object($res))) {
			$map[(int) $o->rowid] = self::UNITS[strtoupper((string) $o->code)] ?? 'C62';
		}
		return $map;
	}
}
