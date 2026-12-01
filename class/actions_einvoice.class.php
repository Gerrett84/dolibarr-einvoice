<?php
/* Copyright (C) 2026 Gerrett84
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       class/actions_einvoice.class.php
 * \ingroup    einvoice
 * \brief      Hooks: XRechnung button on the customer invoice, XML attached to the invoice email
 */

/**
 * Hook class
 */
class ActionsEInvoice
{
	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';
	/** @var string[] */
	public $errors = array();
	/** @var array */
	public $results = array();
	/** @var string */
	public $resprints = '';

	/**
	 * @param DoliDB $db Database
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Generate the XRechnung on request.
	 *
	 * @param array       $parameters Hook parameters
	 * @param CommonObject $object    Object
	 * @param string      $action     Action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function doActions($parameters, &$object, &$action, $hookmanager)
	{
		global $user, $langs;

		if (!$this->inContext($parameters, 'invoicecard') || $action !== 'einvoice_xml' || !is_object($object) || $object->element !== 'facture') {
			return 0;
		}
		if (!$user->hasRight('facture', 'creer')) {
			setEventMessages($langs->trans('NotEnoughPermissions'), null, 'errors');
			$action = '';
			return 0;
		}
		dol_include_once('/einvoice/class/einvoiceexport.class.php');
		$langs->load('einvoice@einvoice');
		if (empty($object->thirdparty)) {
			$object->fetch_thirdparty();
		}
		if (EInvoiceExport::wantedFormat($object->thirdparty) === 'zugferd') {
			// Rebuild the PDF, the hooks below embed the XML
			$model = $object->model_pdf ?: getDolGlobalString('FACTURE_ADDON_PDF');
			$outputlangs = $langs;
			if (getDolGlobalInt('MAIN_MULTILANGS') && !empty($object->thirdparty->default_lang)) {
				$outputlangs = new Translate('', $GLOBALS['conf']);
				$outputlangs->setDefaultLang($object->thirdparty->default_lang);
				$outputlangs->load('einvoice@einvoice');
			}
			if ($object->generateDocument($model, $outputlangs) <= 0) {
				setEventMessages($object->error, $object->errors, 'errors');
			}
		} else {
			self::showResult(EInvoiceExport::generate($this->db, $object));
		}
		header('Location: '.$_SERVER['PHP_SELF'].'?id='.((int) $object->id));
		exit;
	}

	/**
	 * Button on validated customer invoices.
	 *
	 * @param array       $parameters Hook parameters
	 * @param CommonObject $object    Object
	 * @param string      $action     Action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function addMoreActionsButtons($parameters, &$object, &$action, $hookmanager)
	{
		global $user, $langs;

		if (!$this->inContext($parameters, 'invoicecard') || !is_object($object) || $object->element !== 'facture') {
			return 0;
		}
		if ((int) $object->status < 1 || !in_array((int) $object->type, array(0, 1, 2, 3), true) || !$user->hasRight('facture', 'creer')) {
			return 0;
		}
		dol_include_once('/einvoice/class/einvoiceexport.class.php');
		$langs->load('einvoice@einvoice');
		if (empty($object->thirdparty)) {
			$object->fetch_thirdparty();
		}
		if (EInvoiceExport::wantedFormat($object->thirdparty) === 'zugferd') {
			$label = $langs->trans('EInvoiceOutBuildZugferd');
			$help = $langs->trans('EInvoiceOutBuildZugferdHelp');
		} else {
			$exists = is_file(EInvoiceExport::filePath($object));
			$label = $langs->trans($exists ? 'EInvoiceOutRebuild' : 'EInvoiceOutBuild');
			$help = $langs->trans('EInvoiceOutBuildHelp');
		}
		print dolGetButtonAction($help, $label, 'default', $_SERVER['PHP_SELF'].'?id='.((int) $object->id).'&action=einvoice_xml&token='.newToken(), '', true);
		return 0;
	}

	/**
	 * Add the XRechnung to the files of the invoice email.
	 *
	 * @param array       $parameters Hook parameters
	 * @param FormMail    $object     Mail form
	 * @param string      $action     Action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function getFormMail($parameters, &$object, &$action, $hookmanager)
	{
		if (!is_object($object) || empty($object->param['models']) || $object->param['models'] !== 'facture_send' || empty($object->param['id'])) {
			return 0;
		}
		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		dol_include_once('/einvoice/class/einvoiceexport.class.php');
		$f = new Facture($this->db);
		if ($f->fetch((int) $object->param['id']) <= 0) {
			return 0;
		}
		$add = array();
		$path = EInvoiceExport::filePath($f);
		if (is_file($path)) {
			$add[] = $path;
		}
		$f->fetch_thirdparty();
		if (EInvoiceExport::wantsReport($f->thirdparty)) {
			foreach (EInvoiceExport::signedReports($this->db, $f) as $rep) {
				$add[] = $rep['path'];
			}
		}
		if (!$add) {
			return 0;
		}
		$init = isset($object->param['fileinit']) && is_array($object->param['fileinit']) ? $object->param['fileinit'] : array();
		foreach ($add as $p) {
			if (!in_array($p, $init, true)) {
				$init[] = $p;
			}
		}
		$object->param['fileinit'] = $init;
		return 0;
	}

	/** @var string|null PDF_USE_A before we switched it on, null when untouched */
	private $pdfaBefore = null;

	/**
	 * ZUGFeRD: have Dolibarr write the PDF as PDF/A-3 (embedded fonts, colour profile, XMP).
	 * Only for this PDF, the setting is put back in afterPDFCreation.
	 *
	 * @param array       $parameters Hook parameters (file, object, outputlangs)
	 * @param object      $object     Object
	 * @param string      $action     Action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function beforePDFCreation($parameters, &$object, &$action, $hookmanager)
	{
		global $conf;
		if (!self::wantsZugferd($object)) {
			return 0;
		}
		$this->pdfaBefore = isset($conf->global->PDF_USE_A) ? (string) $conf->global->PDF_USE_A : '';
		$conf->global->PDF_USE_A = 3;
		return 0;
	}

	/**
	 * Whenever the PDF of a validated customer invoice is (re)built, build the e-invoice too:
	 * ZUGFeRD into the PDF, or the XRechnung for customers who want one or when one exists
	 * already (keeps it in line with the PDF).
	 *
	 * @param array       $parameters Hook parameters (file, object, outputlangs)
	 * @param object      $pdfmodel   PDF model
	 * @param string      $action     Action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function afterPDFCreation($parameters, &$pdfmodel, &$action, $hookmanager)
	{
		global $conf, $langs;
		$object = $parameters['object'] ?? null;
		$zugferd = $this->pdfaBefore !== null;
		if ($zugferd) {
			if ($this->pdfaBefore === '') {
				unset($conf->global->PDF_USE_A);
			} else {
				$conf->global->PDF_USE_A = $this->pdfaBefore;
			}
			$this->pdfaBefore = null;
		}
		if (!is_object($object) || $object->element !== 'facture' || (int) $object->status < 1
			|| !in_array((int) $object->type, array(0, 1, 2, 3), true)) {
			return 0;
		}
		dol_include_once('/einvoice/class/einvoiceexport.class.php');
		if (empty($object->thirdparty)) {
			$object->fetch_thirdparty();
		}
		$langs->load('einvoice@einvoice');
		if ($zugferd) {
			$res = EInvoiceExport::embedPdf($this->db, $object, (string) ($parameters['file'] ?? ''));
			if (!empty($_SERVER['REQUEST_METHOD'])) {
				self::showResult($res, 'EInvoiceOutCreatedZugferd');
			}
			return 0;
		}
		if (EInvoiceExport::wantedFormat($object->thirdparty) !== 'xrechnung' && !is_file(EInvoiceExport::filePath($object))) {
			return 0;
		}
		$res = EInvoiceExport::generate($this->db, $object);
		if (!empty($_SERVER['REQUEST_METHOD'])) {
			self::showResult($res);
		}
		return 0;
	}

	/**
	 * Print the exemption reason (e.g. § 13b UStG) below the totals of invoices, proposals and
	 * orders that have 0 % lines with a reason, so PDF and e-invoice say the same.
	 *
	 * @param array       $parameters Hook parameters (pdf, object, outputlangs, index, posy)
	 * @param object      $pdfmodel   PDF model
	 * @param string      $action     Action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function afterPDFTotalTable($parameters, &$pdfmodel, &$action, $hookmanager)
	{
		$doc = $parameters['object'] ?? null;
		$pdf = $parameters['pdf'] ?? null;
		if (!is_object($doc) || !is_object($pdf) || !in_array($doc->element ?? '', array('facture', 'propal', 'commande'), true)
			|| !array_key_exists('index', $parameters)) {
			return 0;
		}
		dol_include_once('/einvoice/class/einvoiceexport.class.php');
		$reasons = EInvoiceExport::pdfReasons($doc);
		if (!$reasons) {
			return 0;
		}
		$hl = 4;
		$top = (float) ($parameters['posy'] ?? 0);
		$x = ($pdfmodel->page_largeur ?? 210) < 210 ? 105 : 120;
		$w = ($pdfmodel->page_largeur ?? 210) - ($pdfmodel->marge_droite ?? 10) - $x;
		$y = max((float) $pdf->GetY(), $top + $hl * ($parameters['index'] + 1)) + 2;
		$size = (int) (function_exists('pdf_getPDFFontSize') ? pdf_getPDFFontSize($parameters['outputlangs'] ?? null) : 10) - 2;
		$pdf->SetFont('', '', $size);
		$pdf->SetTextColor(0, 0, 0);
		$pdf->SetXY($x, $y);
		// keep "§ 13b" together
		$text = preg_replace('/§ (?=\d)/u', "§\u{00A0}", implode("\n", $reasons));
		$pdf->MultiCell($w, 3, $text, 0, 'L', false);
		// Row index of the total table, so following parts (payments) start below the note
		$parameters['index'] = (int) ceil(($pdf->GetY() - $top) / $hl) - 1;
		$pdf->SetFont('', '', $size + 1);
		return 0;
	}

	/**
	 * Show errors and warnings of a generation.
	 *
	 * @param array  $res Result of EInvoiceExport::generate()
	 * @param string $ok  Message key on success
	 * @return void
	 */
	public static function showResult($res, $ok = 'EInvoiceOutCreated')
	{
		global $langs;
		if ($res['errors']) {
			setEventMessages($langs->trans('EInvoiceOutFailed'), $res['errors'], 'errors');
		} elseif ($res['file']) {
			setEventMessages($langs->trans($ok, basename($res['file'])), null, 'mesgs');
		}
		if ($res['warnings']) {
			setEventMessages(null, $res['warnings'], 'warnings');
		}
	}

	/**
	 * Validated customer invoice of a customer who wants ZUGFeRD.
	 *
	 * @param object $object Object
	 * @return bool
	 */
	private static function wantsZugferd($object)
	{
		if (!is_object($object) || ($object->element ?? '') !== 'facture' || (int) $object->status < 1
			|| !in_array((int) $object->type, array(0, 1, 2, 3), true)) {
			return false;
		}
		dol_include_once('/einvoice/class/einvoiceexport.class.php');
		if (empty($object->thirdparty)) {
			$object->fetch_thirdparty();
		}
		return EInvoiceExport::wantedFormat($object->thirdparty) === 'zugferd';
	}

	/**
	 * @param array  $parameters Hook parameters
	 * @param string $context    Context
	 * @return bool
	 */
	private function inContext($parameters, $context)
	{
		return !empty($parameters['context']) && in_array($context, explode(':', $parameters['context']), true);
	}
}
