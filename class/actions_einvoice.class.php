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
		$res = EInvoiceExport::generate($this->db, $object);
		self::showResult($res);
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
		$exists = is_file(EInvoiceExport::filePath($object));
		$label = $langs->trans($exists ? 'EInvoiceOutRebuild' : 'EInvoiceOutBuild');
		print dolGetButtonAction($langs->trans('EInvoiceOutBuildHelp'), $label, 'default', $_SERVER['PHP_SELF'].'?id='.((int) $object->id).'&action=einvoice_xml&token='.newToken(), '', true);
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
		$path = EInvoiceExport::filePath($f);
		if (!is_file($path)) {
			return 0;
		}
		$init = isset($object->param['fileinit']) && is_array($object->param['fileinit']) ? $object->param['fileinit'] : array();
		if (!in_array($path, $init, true)) {
			$init[] = $path;
		}
		$object->param['fileinit'] = $init;
		return 0;
	}

	/**
	 * Whenever the PDF of a validated customer invoice is (re)built, build the XRechnung too:
	 * for customers who want one, or when one exists already (keeps it in line with the PDF).
	 *
	 * @param array       $parameters Hook parameters (file, object, outputlangs)
	 * @param object      $pdfmodel   PDF model
	 * @param string      $action     Action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function afterPDFCreation($parameters, &$pdfmodel, &$action, $hookmanager)
	{
		$object = $parameters['object'] ?? null;
		if (!is_object($object) || $object->element !== 'facture' || (int) $object->status < 1
			|| !in_array((int) $object->type, array(0, 1, 2, 3), true)) {
			return 0;
		}
		global $langs;
		dol_include_once('/einvoice/class/einvoiceexport.class.php');
		if (empty($object->thirdparty)) {
			$object->fetch_thirdparty();
		}
		if (EInvoiceExport::wantedFormat($object->thirdparty) !== 'xrechnung' && !is_file(EInvoiceExport::filePath($object))) {
			return 0;
		}
		$langs->load('einvoice@einvoice');
		$res = EInvoiceExport::generate($this->db, $object);
		if (!empty($_SERVER['REQUEST_METHOD'])) {
			self::showResult($res);
		}
		return 0;
	}

	/**
	 * Show errors and warnings of a generation.
	 *
	 * @param array $res Result of EInvoiceExport::generate()
	 * @return void
	 */
	public static function showResult($res)
	{
		global $langs;
		if ($res['errors']) {
			setEventMessages($langs->trans('EInvoiceOutFailed'), $res['errors'], 'errors');
		} elseif ($res['file']) {
			setEventMessages($langs->trans('EInvoiceOutCreated', basename($res['file'])), null, 'mesgs');
		}
		if ($res['warnings']) {
			setEventMessages(null, $res['warnings'], 'warnings');
		}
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
