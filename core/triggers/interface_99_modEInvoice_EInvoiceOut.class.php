<?php
/* Copyright (C) 2026 Gerrett84
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       core/triggers/interface_99_modEInvoice_EInvoiceOut.class.php
 * \ingroup    einvoice
 * \brief      Remove the XRechnung when a customer invoice goes back to draft
 *
 * The XML itself is built after the PDF (hook afterPDFCreation), when the final number is set.
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';

/**
 * Trigger class
 */
class InterfaceEInvoiceOut extends DolibarrTriggers
{
	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
		$this->name = preg_replace('/^Interface/i', '', get_class($this));
		$this->family = 'financial';
		$this->description = 'E-Invoice: remove the XRechnung of an invoice set back to draft';
		$this->version = '1.0';
		$this->picto = 'fa-file-invoice';
	}

	/**
	 * @param string       $action Event code
	 * @param CommonObject $object Object
	 * @param User         $user   User
	 * @param Translate    $langs  Translations
	 * @param Conf         $conf   Configuration
	 * @return int
	 */
	public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
	{
		if ($action !== 'BILL_UNVALIDATE' || !isModEnabled('einvoice') || empty($object->ref)) {
			return 0;
		}
		dol_include_once('/einvoice/class/einvoiceexport.class.php');
		EInvoiceExport::deleteFile($object);
		return 0;
	}
}
