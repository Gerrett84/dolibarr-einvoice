<?php
/* Copyright (C) 2026 Gerrett84
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       class/einvoicexmlbuilder.class.php
 * \ingroup    einvoice
 * \brief      Writes an EN 16931 invoice as UN/CEFACT CII (XRechnung 3.0 or ZUGFeRD/Factur-X EN 16931)
 *
 * Works without Dolibarr: input is a plain array, see build() for the structure.
 * The element order follows the CII D16B schema, which is strict about it.
 */

/**
 * CII writer
 */
class EInvoiceXmlBuilder
{
	const NS_RSM = 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100';
	const NS_RAM = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';
	const NS_UDT = 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100';
	const NS_QDT = 'urn:un:unece:uncefact:data:standard:QualifiedDataType:100';

	/** Specification identifiers (BT-24) */
	const GUIDELINE_XRECHNUNG = 'urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0';
	const GUIDELINE_EN16931 = 'urn:cen.eu:en16931:2017';
	/** Business process (BT-23), expected by XRechnung */
	const PROCESS_PEPPOL = 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0';

	/** @var string[] Output buffer */
	private $out = array();

	/**
	 * Build the XML.
	 *
	 * $d keys:
	 *  profile           'xrechnung' | 'en16931'
	 *  type_code         UNTDID 1001 (380, 381, 384, 326, 875 ...)
	 *  number, issue_date (Y-m-d), due_date, currency
	 *  notes             list of ['text' => , 'subject' => '' | 'AAI' | 'REG' ...]
	 *  buyer_reference   BT-10
	 *  order_reference   BT-13, contract_reference BT-12
	 *  preceding         list of ['number' => , 'date' => ] (BG-3)
	 *  attachments       list of ['id', 'name', 'filename', 'mime', 'content' (raw bytes, omitted for ZUGFeRD where
	 *                    the file is embedded into the PDF)] (BG-24, e.g. signed service report)
	 *  delivery_date     BT-72, period ['start' => , 'end' => ] (BG-14)
	 *  seller / buyer    party arrays (see party())
	 *  ship_to           ['name', 'address1', 'address2', 'zip', 'city', 'country'] or null
	 *  payment           ['code' => '58', 'iban', 'bic', 'account_name', 'remittance']
	 *  payment_terms     text (BT-20)
	 *  lines             list of ['id', 'name', 'description', 'seller_id', 'qty', 'unit',
	 *                    'net_price', 'gross_price', 'price_discount', 'line_total', 'vat_category', 'vat_rate', 'note']
	 *  vat               list of ['category', 'rate', 'basis', 'amount', 'exemption_reason', 'exemption_code']
	 *  totals            ['line_total', 'tax_basis', 'tax_total', 'grand_total', 'prepaid', 'due']
	 *
	 * @param array $d Invoice data
	 * @return string XML
	 */
	public function build(array $d)
	{
		$this->out = array();
		$cur = $d['currency'] ?? 'EUR';

		$this->raw('<?xml version="1.0" encoding="UTF-8"?>');
		$this->raw('<rsm:CrossIndustryInvoice xmlns:rsm="'.self::NS_RSM.'" xmlns:ram="'.self::NS_RAM.'" xmlns:udt="'.self::NS_UDT.'" xmlns:qdt="'.self::NS_QDT.'">');

		// Context
		$this->open('rsm:ExchangedDocumentContext');
		if (($d['profile'] ?? 'xrechnung') === 'xrechnung') {
			$this->open('ram:BusinessProcessSpecifiedDocumentContextParameter');
			$this->el('ram:ID', self::PROCESS_PEPPOL);
			$this->close('ram:BusinessProcessSpecifiedDocumentContextParameter');
		}
		$this->open('ram:GuidelineSpecifiedDocumentContextParameter');
		$this->el('ram:ID', ($d['profile'] ?? 'xrechnung') === 'xrechnung' ? self::GUIDELINE_XRECHNUNG : self::GUIDELINE_EN16931);
		$this->close('ram:GuidelineSpecifiedDocumentContextParameter');
		$this->close('rsm:ExchangedDocumentContext');

		// Document
		$this->open('rsm:ExchangedDocument');
		$this->el('ram:ID', $d['number']);
		$this->el('ram:TypeCode', $d['type_code']);
		$this->date('ram:IssueDateTime', $d['issue_date']);
		foreach (($d['notes'] ?? array()) as $note) {
			if (trim((string) $note['text']) === '') {
				continue;
			}
			$this->open('ram:IncludedNote');
			$this->el('ram:Content', $note['text']);
			if (!empty($note['subject'])) {
				$this->el('ram:SubjectCode', $note['subject']);
			}
			$this->close('ram:IncludedNote');
		}
		$this->close('rsm:ExchangedDocument');

		$this->open('rsm:SupplyChainTradeTransaction');

		// Lines
		foreach ($d['lines'] as $l) {
			$this->line($l, $cur);
		}

		// Agreement
		$this->open('ram:ApplicableHeaderTradeAgreement');
		$this->el('ram:BuyerReference', $d['buyer_reference'] ?? '');
		$this->party('ram:SellerTradeParty', $d['seller'], true);
		$this->party('ram:BuyerTradeParty', $d['buyer'], false);
		if (!empty($d['order_reference'])) {
			$this->open('ram:BuyerOrderReferencedDocument');
			$this->el('ram:IssuerAssignedID', $d['order_reference']);
			$this->close('ram:BuyerOrderReferencedDocument');
		}
		if (!empty($d['contract_reference'])) {
			$this->open('ram:ContractReferencedDocument');
			$this->el('ram:IssuerAssignedID', $d['contract_reference']);
			$this->close('ram:ContractReferencedDocument');
		}
		foreach (($d['attachments'] ?? array()) as $a) {
			// Supporting document (BG-24), TypeCode 916 = additional document
			$this->open('ram:AdditionalReferencedDocument');
			$this->el('ram:IssuerAssignedID', $a['id']);
			$this->el('ram:TypeCode', '916');
			if (!empty($a['name'])) {
				$this->el('ram:Name', $a['name']);
			}
			if (isset($a['content'])) {
				$this->raw('<ram:AttachmentBinaryObject mimeCode="'.self::esc($a['mime']).'" filename="'.self::esc($a['filename']).'">'
					.base64_encode($a['content']).'</ram:AttachmentBinaryObject>');
			}
			$this->close('ram:AdditionalReferencedDocument');
		}
		$this->close('ram:ApplicableHeaderTradeAgreement');

		// Delivery
		$this->open('ram:ApplicableHeaderTradeDelivery');
		if (!empty($d['ship_to'])) {
			$s = $d['ship_to'];
			$this->open('ram:ShipToTradeParty');
			$this->el('ram:Name', $s['name']);
			$this->address($s);
			$this->close('ram:ShipToTradeParty');
		}
		if (!empty($d['delivery_date'])) {
			$this->open('ram:ActualDeliverySupplyChainEvent');
			$this->date('ram:OccurrenceDateTime', $d['delivery_date']);
			$this->close('ram:ActualDeliverySupplyChainEvent');
		}
		$this->close('ram:ApplicableHeaderTradeDelivery');

		// Settlement
		$this->open('ram:ApplicableHeaderTradeSettlement');
		$p = $d['payment'] ?? array();
		if (!empty($p['remittance'])) {
			$this->el('ram:PaymentReference', $p['remittance']);
		}
		$this->el('ram:InvoiceCurrencyCode', $cur);
		if (!empty($p['code'])) {
			$this->open('ram:SpecifiedTradeSettlementPaymentMeans');
			$this->el('ram:TypeCode', $p['code']);
			if (!empty($p['iban'])) {
				$this->open('ram:PayeePartyCreditorFinancialAccount');
				$this->el('ram:IBANID', preg_replace('/\s+/', '', $p['iban']));
				if (!empty($p['account_name'])) {
					$this->el('ram:AccountName', $p['account_name']);
				}
				$this->close('ram:PayeePartyCreditorFinancialAccount');
				if (!empty($p['bic'])) {
					$this->open('ram:PayeeSpecifiedCreditorFinancialInstitution');
					$this->el('ram:BICID', preg_replace('/\s+/', '', $p['bic']));
					$this->close('ram:PayeeSpecifiedCreditorFinancialInstitution');
				}
			}
			$this->close('ram:SpecifiedTradeSettlementPaymentMeans');
		}
		foreach ($d['vat'] as $v) {
			$this->open('ram:ApplicableTradeTax');
			$this->amount('ram:CalculatedAmount', $v['amount']);
			$this->el('ram:TypeCode', 'VAT');
			if (!empty($v['exemption_reason'])) {
				$this->el('ram:ExemptionReason', $v['exemption_reason']);
			}
			$this->amount('ram:BasisAmount', $v['basis']);
			$this->el('ram:CategoryCode', $v['category']);
			if (!empty($v['exemption_code'])) {
				$this->el('ram:ExemptionReasonCode', $v['exemption_code']);
			}
			$this->el('ram:RateApplicablePercent', self::num($v['rate'], 2, 0));
			$this->close('ram:ApplicableTradeTax');
		}
		if (!empty($d['period']['start']) && !empty($d['period']['end'])) {
			$this->period($d['period']);
		}
		if (!empty($d['payment_terms']) || !empty($d['due_date'])) {
			$this->open('ram:SpecifiedTradePaymentTerms');
			if (!empty($d['payment_terms'])) {
				$this->el('ram:Description', $d['payment_terms']);
			}
			if (!empty($d['due_date'])) {
				$this->date('ram:DueDateDateTime', $d['due_date']);
			}
			$this->close('ram:SpecifiedTradePaymentTerms');
		}
		$t = $d['totals'];
		$this->open('ram:SpecifiedTradeSettlementHeaderMonetarySummation');
		$this->amount('ram:LineTotalAmount', $t['line_total']);
		$this->amount('ram:TaxBasisTotalAmount', $t['tax_basis']);
		$this->amount('ram:TaxTotalAmount', $t['tax_total'], $cur);
		$this->amount('ram:GrandTotalAmount', $t['grand_total']);
		if (!empty($t['prepaid'])) {
			$this->amount('ram:TotalPrepaidAmount', $t['prepaid']);
		}
		$this->amount('ram:DuePayableAmount', $t['due']);
		$this->close('ram:SpecifiedTradeSettlementHeaderMonetarySummation');
		foreach (($d['preceding'] ?? array()) as $pre) {
			$this->open('ram:InvoiceReferencedDocument');
			$this->el('ram:IssuerAssignedID', $pre['number']);
			if (!empty($pre['date'])) {
				$this->open('ram:FormattedIssueDateTime');
				$this->raw('<qdt:DateTimeString format="102">'.self::ymd($pre['date']).'</qdt:DateTimeString>');
				$this->close('ram:FormattedIssueDateTime');
			}
			$this->close('ram:InvoiceReferencedDocument');
		}
		$this->close('ram:ApplicableHeaderTradeSettlement');

		$this->close('rsm:SupplyChainTradeTransaction');
		$this->raw('</rsm:CrossIndustryInvoice>');

		return implode("\n", $this->out)."\n";
	}

	/**
	 * Invoice line (BG-25)
	 *
	 * @param array  $l   Line
	 * @param string $cur Currency
	 * @return void
	 */
	private function line(array $l, $cur)
	{
		$this->open('ram:IncludedSupplyChainTradeLineItem');
		$this->open('ram:AssociatedDocumentLineDocument');
		$this->el('ram:LineID', $l['id']);
		if (!empty($l['note'])) {
			$this->open('ram:IncludedNote');
			$this->el('ram:Content', $l['note']);
			$this->close('ram:IncludedNote');
		}
		$this->close('ram:AssociatedDocumentLineDocument');

		$this->open('ram:SpecifiedTradeProduct');
		if (!empty($l['seller_id'])) {
			$this->el('ram:SellerAssignedID', $l['seller_id']);
		}
		$this->el('ram:Name', $l['name']);
		if (!empty($l['description'])) {
			$this->el('ram:Description', $l['description']);
		}
		$this->close('ram:SpecifiedTradeProduct');

		$this->open('ram:SpecifiedLineTradeAgreement');
		if (isset($l['gross_price']) && $l['gross_price'] !== null) {
			$this->open('ram:GrossPriceProductTradePrice');
			$this->el('ram:ChargeAmount', self::num($l['gross_price'], 6, 2));
			if (!empty($l['price_discount'])) {
				$this->open('ram:AppliedTradeAllowanceCharge');
				$this->open('ram:ChargeIndicator');
				$this->el('udt:Indicator', 'false');
				$this->close('ram:ChargeIndicator');
				$this->el('ram:ActualAmount', self::num($l['price_discount'], 6, 2));
				$this->close('ram:AppliedTradeAllowanceCharge');
			}
			$this->close('ram:GrossPriceProductTradePrice');
		}
		$this->open('ram:NetPriceProductTradePrice');
		$this->el('ram:ChargeAmount', self::num($l['net_price'], 6, 2));
		$this->close('ram:NetPriceProductTradePrice');
		$this->close('ram:SpecifiedLineTradeAgreement');

		$this->open('ram:SpecifiedLineTradeDelivery');
		$this->raw('<ram:BilledQuantity unitCode="'.self::esc($l['unit'] ?: 'C62').'">'.self::num($l['qty'], 4, 0).'</ram:BilledQuantity>');
		$this->close('ram:SpecifiedLineTradeDelivery');

		$this->open('ram:SpecifiedLineTradeSettlement');
		$this->open('ram:ApplicableTradeTax');
		$this->el('ram:TypeCode', 'VAT');
		$this->el('ram:CategoryCode', $l['vat_category']);
		$this->el('ram:RateApplicablePercent', self::num($l['vat_rate'], 2, 0));
		$this->close('ram:ApplicableTradeTax');
		if (!empty($l['period']['start']) && !empty($l['period']['end'])) {
			$this->period($l['period']);
		}
		$this->open('ram:SpecifiedTradeSettlementLineMonetarySummation');
		$this->amount('ram:LineTotalAmount', $l['line_total']);
		$this->close('ram:SpecifiedTradeSettlementLineMonetarySummation');
		$this->close('ram:SpecifiedLineTradeSettlement');

		$this->close('ram:IncludedSupplyChainTradeLineItem');
	}

	/**
	 * Seller or buyer (BG-4 / BG-7)
	 *
	 * keys: id, name, legal_id, legal_info, contact_name, contact_phone, contact_email,
	 *       address1, address2, zip, city, country, email, email_scheme, vat_id, tax_number
	 *
	 * @param string $tag    Element
	 * @param array  $p      Party
	 * @param bool   $seller Seller (tax number allowed)
	 * @return void
	 */
	private function party($tag, array $p, $seller)
	{
		$this->open($tag);
		if (!empty($p['id'])) {
			$this->el('ram:ID', $p['id']);
		}
		$this->el('ram:Name', $p['name']);
		if (!empty($p['legal_info'])) {
			$this->el('ram:Description', $p['legal_info']);
		}
		if (!empty($p['legal_id'])) {
			$this->open('ram:SpecifiedLegalOrganization');
			$this->el('ram:ID', $p['legal_id']);
			$this->close('ram:SpecifiedLegalOrganization');
		}
		if (!empty($p['contact_name']) || !empty($p['contact_phone']) || !empty($p['contact_email'])) {
			$this->open('ram:DefinedTradeContact');
			if (!empty($p['contact_name'])) {
				$this->el('ram:PersonName', $p['contact_name']);
			}
			if (!empty($p['contact_phone'])) {
				$this->open('ram:TelephoneUniversalCommunication');
				$this->el('ram:CompleteNumber', $p['contact_phone']);
				$this->close('ram:TelephoneUniversalCommunication');
			}
			if (!empty($p['contact_email'])) {
				$this->open('ram:EmailURIUniversalCommunication');
				$this->el('ram:URIID', $p['contact_email']);
				$this->close('ram:EmailURIUniversalCommunication');
			}
			$this->close('ram:DefinedTradeContact');
		}
		$this->address($p);
		if (!empty($p['email'])) {
			$this->open('ram:URIUniversalCommunication');
			$this->raw('<ram:URIID schemeID="'.self::esc($p['email_scheme'] ?? 'EM').'">'.self::esc($p['email']).'</ram:URIID>');
			$this->close('ram:URIUniversalCommunication');
		}
		if (!empty($p['vat_id'])) {
			$this->open('ram:SpecifiedTaxRegistration');
			$this->raw('<ram:ID schemeID="VA">'.self::esc(preg_replace('/\s+/', '', $p['vat_id'])).'</ram:ID>');
			$this->close('ram:SpecifiedTaxRegistration');
		}
		if ($seller && !empty($p['tax_number'])) {
			$this->open('ram:SpecifiedTaxRegistration');
			$this->raw('<ram:ID schemeID="FC">'.self::esc($p['tax_number']).'</ram:ID>');
			$this->close('ram:SpecifiedTaxRegistration');
		}
		$this->close($tag);
	}

	/**
	 * Postal address
	 *
	 * @param array $a Address
	 * @return void
	 */
	private function address(array $a)
	{
		$this->open('ram:PostalTradeAddress');
		if (!empty($a['zip'])) {
			$this->el('ram:PostcodeCode', $a['zip']);
		}
		if (!empty($a['address1'])) {
			$this->el('ram:LineOne', $a['address1']);
		}
		if (!empty($a['address2'])) {
			$this->el('ram:LineTwo', $a['address2']);
		}
		if (!empty($a['city'])) {
			$this->el('ram:CityName', $a['city']);
		}
		$this->el('ram:CountryID', $a['country'] ?: 'DE');
		$this->close('ram:PostalTradeAddress');
	}

	/**
	 * Billing period
	 *
	 * @param array $p ['start', 'end']
	 * @return void
	 */
	private function period(array $p)
	{
		$this->open('ram:BillingSpecifiedPeriod');
		$this->date('ram:StartDateTime', $p['start']);
		$this->date('ram:EndDateTime', $p['end']);
		$this->close('ram:BillingSpecifiedPeriod');
	}

	/**
	 * @param string $tag  Element
	 * @param string $date Y-m-d
	 * @return void
	 */
	private function date($tag, $date)
	{
		$this->open($tag);
		$this->raw('<udt:DateTimeString format="102">'.self::ymd($date).'</udt:DateTimeString>');
		$this->close($tag);
	}

	/**
	 * @param string      $tag      Element
	 * @param float       $value    Amount
	 * @param string|null $currency Currency attribute
	 * @return void
	 */
	private function amount($tag, $value, $currency = null)
	{
		$attr = $currency ? ' currencyID="'.self::esc($currency).'"' : '';
		$this->raw('<'.$tag.$attr.'>'.self::num($value, 2, 2).'</'.$tag.'>');
	}

	/**
	 * @param string $tag   Element
	 * @param mixed  $value Text
	 * @return void
	 */
	private function el($tag, $value)
	{
		$this->raw('<'.$tag.'>'.self::esc((string) $value).'</'.$tag.'>');
	}

	/**
	 * @param string $tag Element
	 * @return void
	 */
	private function open($tag)
	{
		$this->raw('<'.$tag.'>');
	}

	/**
	 * @param string $tag Element
	 * @return void
	 */
	private function close($tag)
	{
		$this->raw('</'.$tag.'>');
	}

	/**
	 * @param string $s Raw XML
	 * @return void
	 */
	private function raw($s)
	{
		$this->out[] = $s;
	}

	/**
	 * Escape text for XML, drop characters XML 1.0 does not allow.
	 *
	 * @param string $s Text
	 * @return string
	 */
	public static function esc($s)
	{
		$s = (string) $s;
		if (!mb_check_encoding($s, 'UTF-8')) {
			$s = mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
		}
		$s = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s);
		return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
	}

	/**
	 * Decimal number without thousands separator.
	 *
	 * @param float $v   Value
	 * @param int   $max Maximum decimals
	 * @param int   $min Minimum decimals
	 * @return string
	 */
	public static function num($v, $max, $min)
	{
		$s = number_format(round((float) $v, $max), $max, '.', '');
		if (strpos($s, '.') !== false) {
			$s = rtrim($s, '0');
			$dec = strlen(substr(strrchr($s, '.'), 1));
			if ($dec < $min) {
				$s .= str_repeat('0', $min - $dec);
			}
			$s = rtrim($s, '.');
		}
		if ($s === '-0' || preg_match('/^-0(\.0+)?$/', $s)) {
			$s = substr($s, 1);
		}
		return $s;
	}

	/**
	 * @param string $date Y-m-d
	 * @return string Ymd
	 */
	private static function ymd($date)
	{
		return str_replace('-', '', substr((string) $date, 0, 10));
	}
}
