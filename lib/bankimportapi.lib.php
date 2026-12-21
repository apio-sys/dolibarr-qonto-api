<?php
/* Copyright (C) 2020 SuperAdmin <florian.dufourg@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    bankimportapi/lib/bankimportapi.lib.php
 * \ingroup bankimportapi
 * \brief   Library files with common functions for BankImportApi
 */

dol_include_once('/bankimportapi/class/importedline.class.php');


/**
 * Escapes a stored or Qonto value for HTML text or a quoted attribute, keeping it exactly as it is
 *
 * dol_escape_htmltag() is not used: it decodes the named entities first, so a label holding "&eacute;" would be shown,
 * and posted back to the endpoints by the dialogs, as the accented letter. It stays for the error messages of the core,
 * whose translations hold such entities.
 *
 * @param  mixed  $value Raw value
 * @return string        Escaped value
 */
function bankimportapiEscape($value)
{
	return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
}


/**
 * Whether the "create and pay" actions are enabled (setting BANKIMPORTAPI_ALLOW_CREATE).
 * On when the setting does not exist yet. Same test as in security_ajax.inc.php.
 *
 * @return bool
 */
function bankimportapiCreateAllowed()
{
	global $conf;
	return !isset($conf->global->BANKIMPORTAPI_ALLOW_CREATE) || (string) $conf->global->BANKIMPORTAPI_ALLOW_CREATE !== '0';
}


/**
 * Whether a record exists in an entity that the current one may use
 *
 * restrictedArea() does not tell: without the multicompany module it accepts a third party that does not exist.
 *
 * @param  string $table   Table, without prefix
 * @param  string $element Element name for getEntity()
 * @param  int    $id      Id received from the browser
 * @return bool
 */
function bankimportapiInEntity($table, $element, $id)
{
	global $db;

	$resql = $db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX.$table." WHERE rowid = ".((int) $id)." AND entity IN (".getEntity($element).")");
	if (!$resql) {
		dol_syslog(__FUNCTION__.' SQL error: '.$db->lasterror(), LOG_ERR);
		return false;
	}
	return $db->fetch_object($resql)->nb > 0;
}


/**
 * Whether the user may see a bank account, with the same check as the bank pages of the core
 *
 * @param  int  $bankId Dolibarr bank account id
 * @return bool
 */
function bankimportapiBankAccountAllowed($bankId)
{
	global $user;

	return bankimportapiInEntity('bank_account', 'bank_account', $bankId)
		&& restrictedArea($user, 'banque', (int) $bankId, 'bank_account&bank_account', '', '', 'rowid', 0, 1) > 0;
}


/**
 * Whether the user may work on the transactions of a bank account: one they may see, linked to a bank API
 *
 * @param  int  $bankId Dolibarr bank account id
 * @return bool
 */
function bankimportapiBankAccountUsable($bankId)
{
	global $db;

	if (!bankimportapiBankAccountAllowed($bankId)) {
		return false;
	}
	require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
	$account = new Account($db);
	return $account->fetch((int) $bankId) > 0 && !empty($account->array_options['options_bank_name_api']);
}


/**
 * Checks the bank account received by an endpoint that imports or links a transaction
 *
 * @param  array $retour Result of the endpoint: 'error' count and 'message'
 * @param  int   $bankId Dolibarr bank account id
 * @return array         $retour, with an error when the account is missing or refused
 */
function bankimportapiCheckBankAccount($retour, $bankId)
{
	global $langs;

	if (empty($bankId)) {
		$retour['error']++;
		$retour['message'] .= $langs->trans("EmptyBankid").'<br>';
	} elseif (!bankimportapiBankAccountUsable($bankId)) {
		$retour['error']++;
		$retour['message'] .= $langs->trans("BankAccountNotValid").'<br>';
	}

	return $retour;
}


/**
 * Whether the user may see a third party, with the same check as the core: external users only see their own company,
 * and users without the "see all third parties" permission only those they are the sales representative of
 *
 * @param  int  $socid Third party id
 * @return bool
 */
function bankimportapiThirdpartyAllowed($socid)
{
	global $user;

	return bankimportapiInEntity('societe', 'societe', $socid)
		&& restrictedArea($user, 'societe', (int) $socid, '&societe', '', 'fk_soc', 'rowid', 0, 1) > 0;
}


/**
 * Whether every invoice belongs to the third party of the request, itself checked by bankimportapiThirdpartyAllowed()
 *
 * Without it, an allowed third party would be enough to pay the invoices of any other one.
 *
 * @param  string $table   'facture' or 'facture_fourn'
 * @param  array  $ids     Invoice ids
 * @param  int    $socid   Third party id
 * @return bool
 */
function bankimportapiInvoicesAllowed($table, $ids, $socid)
{
	global $db;

	// The ids come from field names ("amount_12"): PHP only turns the keys that are whole numbers into integers
	if (empty($ids) || count(array_filter($ids, 'is_int')) != count($ids)) {
		return false;
	}

	$sql = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX.$table;
	$sql .= " WHERE rowid IN (".implode(',', $ids).") AND (fk_soc = ".((int) $socid);
	if ($table == 'facture' && getDolGlobalString('FACTURE_PAYMENTS_ON_SUBSIDIARY_COMPANIES')) {
		// With this setting of the core, a customer also pays the invoices of its subsidiaries
		$sql .= " OR fk_soc IN (SELECT rowid FROM ".MAIN_DB_PREFIX."societe WHERE parent = ".((int) $socid).")";
	}
	$sql .= ")";
	$sql .= " AND entity IN (".getEntity($table == 'facture' ? 'invoice' : 'supplier_invoice').")";
	$resql = $db->query($sql);
	if (!$resql) {
		dol_syslog(__FUNCTION__.' SQL error: '.$db->lasterror(), LOG_ERR);
		return false;
	}
	return $db->fetch_object($resql)->nb == count($ids);
}


/**
 * Whether the user may link a transaction to an existing payment: it is in the entity, and for the payment of
 * invoices, the user may see their third parties
 *
 * With FACTURE_PAYMENTS_ON_SUBSIDIARY_COMPANIES, "pay invoices" of a customer accepts the invoices of its
 * subsidiaries: seeing the parent company is then enough, or that payment could not be linked. Vendor invoices are
 * only paid for their own third party, whatever this setting.
 *
 * @param  string $linkType  Type of link of the "link" dialog
 * @param  int    $paymentId Id of the payment, or of the VAT for the type 'tva'
 * @return bool              false too when the type is unknown
 */
function bankimportapiPaymentAllowed($linkType, $paymentId)
{
	global $db;

	// Table of the payment, then the table that holds its entity and the column leading to it when it has none
	$sources = array(
		'payment' => array('paiement', 'invoice'),
		'payment_supplier' => array('paiementfourn', 'supplier_invoice'),
		'tva' => array('tva', 'tva'),
		'chargesociales' => array('paiementcharge', 'chargesociales', 'chargesociales', 'fk_charge'),
		'payment_salary' => array('payment_salary', 'salary'),
		'payment_expensereport' => array('payment_expensereport', 'expensereport', 'expensereport', 'fk_expensereport'),
		'payment_loan' => array('payment_loan', 'loan', 'loan', 'fk_loan'),
		'payment_donation' => array('payment_donation', 'don', 'don', 'fk_donation'),
		'payment_various' => array('payment_various', 'payment_various'),
	);
	if (!isset($sources[$linkType])) {
		return false;
	}
	$source = $sources[$linkType];

	if (isset($source[2])) {
		$sql = "SELECT e.rowid FROM ".MAIN_DB_PREFIX.$source[0]." as p INNER JOIN ".MAIN_DB_PREFIX.$source[2]." as e ON e.rowid = p.".$source[3];
	} else {
		$sql = "SELECT p.rowid FROM ".MAIN_DB_PREFIX.$source[0]." as p";
	}
	$sql .= " WHERE p.rowid = ".((int) $paymentId)." AND ".(isset($source[2]) ? 'e' : 'p').".entity IN (".getEntity($source[1]).")";
	$resql = $db->query($sql);
	if (!$resql) {
		dol_syslog(__FUNCTION__.' SQL error: '.$db->lasterror(), LOG_ERR);
		return false;
	}
	if ($db->num_rows($resql) == 0) {
		return false;
	}

	if ($linkType == 'payment') {
		$sql = "SELECT DISTINCT f.fk_soc, s.parent FROM ".MAIN_DB_PREFIX."paiement_facture as pf INNER JOIN ".MAIN_DB_PREFIX."facture as f ON f.rowid = pf.fk_facture INNER JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc WHERE pf.fk_paiement = ".((int) $paymentId);
	} elseif ($linkType == 'payment_supplier') {
		$sql = "SELECT DISTINCT f.fk_soc FROM ".MAIN_DB_PREFIX."paiementfourn_facturefourn as pf INNER JOIN ".MAIN_DB_PREFIX."facture_fourn as f ON f.rowid = pf.fk_facturefourn WHERE pf.fk_paiementfourn = ".((int) $paymentId);
	} else {
		return true;
	}
	$resql = $db->query($sql);
	if (!$resql) {
		dol_syslog(__FUNCTION__.' SQL error: '.$db->lasterror(), LOG_ERR);
		return false;
	}
	$subsidiaries = $linkType == 'payment' && getDolGlobalString('FACTURE_PAYMENTS_ON_SUBSIDIARY_COMPANIES');
	while ($obj = $db->fetch_object($resql)) {
		if (!bankimportapiThirdpartyAllowed($obj->fk_soc) && !($subsidiaries && bankimportapiThirdpartyAllowed($obj->parent))) {
			return false;
		}
	}
	return true;
}


/**
 * Amount of a payment typed in the "pay invoices" dialogs, in the number format of the user
 *
 * Rounded as the core rounds each payment, so that the total compared to the transaction is the total paid.
 *
 * @param  string       $value Value typed
 * @return float|string        The amount, or a string that is_numeric() refuses when it is not one ('' when empty)
 */
function bankimportapiTypedAmount($value)
{
	$value = trim($value);
	// price2num() drops what is not a digit, so "12abc" would be paid as 12
	if (!is_numeric($value) && preg_match("/[^0-9.,'\p{Z}\p{Sc}-]/u", $value)) {
		return $value;
	}
	$amount = price2num($value);

	return is_numeric($amount) ? (float) price2num($amount, 'MT') : $amount;
}


/**
 * Prepare admin pages header
 *
 * @return array
 */
function bankimportapiAdminPrepareHead()
{
	global $langs, $conf;

	$langs->load("bankimportapi@bankimportapi");

	$h = 0;
	$head = array();

	$head[$h][0] = dol_buildpath("/bankimportapi/admin/setup.php", 1);
	$head[$h][1] = $langs->trans("Settings");
	$head[$h][2] = 'settings';
	$h++;
	$head[$h][0] = dol_buildpath("/bankimportapi/admin/about.php", 1);
	$head[$h][1] = $langs->trans("About");
	$head[$h][2] = 'about';
	$h++;

	// Show more tabs from modules
	// Entries must be declared in modules descriptor with line
	//$this->tabs = array(
	//	'entity:+tabname:Title:@bankimportapi:/bankimportapi/mypage.php?id=__ID__'
	//); // to add new tab
	//$this->tabs = array(
	//	'entity:-tabname:Title:@bankimportapi:/bankimportapi/mypage.php?id=__ID__'
	//); // to remove a tab
	complete_head_from_modules($conf, $langs, null, $head, $h, 'bankimportapi');

	return $head;
}

//Check if date is valid date
function validateDate($date,$format = 'Y-m-d H:i:s'){
	$d = DateTime::createFromFormat($format,$date);
	return $d && $d->format($format) == $date;
}

//Convert date Post to date
function convertDatePost($date,$originFormat = 'dd/mm/yyyy',$outFormat = 'Y-m-d H:i:s'){
	
	$error = 0;
	$date = trim($date);
	$date = substr($date, 0, strlen($originFormat));

	if($originFormat == "dd/mm/yyyy"){
		$originFormat = 'd/m/Y';
		
	} else if($originFormat == "dd-mm-yyyy"){
		$originFormat = 'd-m-Y';

	} else if($originFormat == "dd.mm.yyyy"){
		$date = str_replace(".","-",$date);
		$originFormat = 'd-m-Y';
		
	} else if($originFormat == "dd.mm.yy"){
		$date = str_replace(".","-",$date);
		$originFormat = 'd-m-y';
		
	} else if($originFormat == "yyyy/mm/dd"){
		$originFormat = 'Y/m/d';
		
	} else if($originFormat == "yyyy-mm-dd"){
		$originFormat = 'Y-m-d';
		
	} else if($originFormat == "mm-dd-yy"){
		$originFormat = 'm-d-y';
		
	}
		
	if (isTimestamp($date)){
		$timestamp = $date;
	}else{
		$dtime = DateTime::createFromFormat($originFormat,$date);

		if(empty($dtime)){
			$error++;
		}else{
			// createFromFormat() keeps the current time of day: use noon, as the core forms do (dol_mktime(12, 0, 0, ...)),
			// so the day does not change with the timezone or when days are added across a DST change.
			$dtime->setTime(12, 0, 0);
			$timestamp = $dtime->getTimestamp();
		}
		
	}

	if(empty($error)){
		return date($outFormat, $timestamp);
	}else{
		return "";
	}

	
}


//Check if timestamp
/**
 * @param string $string
 * @return bool
 */
function isTimestamp($string)
{
    try {
        new DateTime('@' . $string);
    } catch(Exception $e) {
        return false;
    }
    return true;
}

//getNomUrl depending on type of element
/**
 * @param string $string
 * @return bool
 */
function flo_getNomUrl($idElement,$typeOfElement)
{
	
	global $db;


	
	switch ($typeOfElement) {
		case "payment_supplier":
			require_once DOL_DOCUMENT_ROOT.'/fourn/class/paiementfourn.class.php';
			$paiement = new PaiementFourn($db);
			$paiement->fetch($idElement);
			return $paiement->getNomUrl(1,'','',1);
			break;
			
		case "tva":
			require_once DOL_DOCUMENT_ROOT.'/compta/tva/class/tva.class.php';
			$tva = new Tva($db);
			$tva->fetch($idElement);
			return $tva->getNomUrl(1);
			break;
			
		case "payment_salary":
			require_once DOL_DOCUMENT_ROOT.'/salaries/class/paymentsalary.class.php';
			$salaryPayment = new PaymentSalary($db);
			$salaryPayment->fetch($idElement);
			return $salaryPayment->getNomUrl(1);
			break;

			
		case "salaries":
			require_once DOL_DOCUMENT_ROOT.'/salaries/class/salary.class.php';
			$salary= new Salary($db);
			$salary->fetch($idElement);
			return $salary->getNomUrl(1);
			break;
			
		case "chargesociales":
			// "Create and pay" and "link" both store the id of the social contribution payment, not of the contribution
			require_once DOL_DOCUMENT_ROOT.'/compta/sociales/class/paymentsocialcontribution.class.php';
			$chargePayment = new PaymentSocialContribution($db);
			$chargePayment->fetch($idElement);
			return $chargePayment->getNomUrl(1);
			break;
			
		case "payment_loan":
			require_once DOL_DOCUMENT_ROOT.'/loan/class/paymentloan.class.php';
			$chargePayment = new PaymentLoan($db);
			$chargePayment->fetch($idElement);
			return $chargePayment->getNomUrl(1);
			break;
			
		case "payment":
			require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
			$chargePayment = new Paiement($db);
			$chargePayment->fetch($idElement);
			return $chargePayment->getNomUrl(1);
			break;
			
		case "payment_expensereport":
			require_once DOL_DOCUMENT_ROOT.'/expensereport/class/paymentexpensereport.class.php';
			$chargePayment = new PaymentExpenseReport($db);
			$chargePayment->fetch($idElement);
			return $chargePayment->getNomUrl(1);
			break;
			
		case "payment_donation":
			require_once DOL_DOCUMENT_ROOT.'/don/class/don.class.php';
			$chargePayment = new Don($db);
			$chargePayment->fetch($idElement);
			return $chargePayment->getNomUrl(1);
			break;
			
		case "payment_various":
			require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/paymentvarious.class.php';
			$chargePayment = new PaymentVarious($db);
			$chargePayment->fetch($idElement);
			return $chargePayment->getNomUrl(1);
			break;
			
	}
}


//Rapprochement
function rapprocher($releve,$bank_line_id){
	global $db, $user, $langs;

	require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
	// The core translates its BANK_STATEMENT_REGEX_RULE error during the call
	$langs->load('errors');

	$retour = array('error' => 0, 'message' => '');

	// The statement name comes from the browser: update_conciliation() escapes it, records who reconciled the line
	// and applies the BANK_STATEMENT_REGEX_RULE setting
	$line = new AccountLine($db);
	if ($line->fetch((int) $bank_line_id) <= 0) {
		$retour['error']++;
		$retour['message'] .= 'Error while "rapprochement" <br>';
		return $retour;
	}
	$line->num_releve = $releve;

	$transactionLevel = $db->transaction_opened;
	if ($line->update_conciliation($user, 0, 1) < 0) {
		// update_conciliation() returns without closing its transaction when the statement doesn't match BANK_STATEMENT_REGEX_RULE
		while ($db->transaction_opened > $transactionLevel) {
			$db->rollback();
		}
		$retour['error']++;
		$retour['message'] .= dol_escape_htmltag('Error while "rapprochement": '.($line->error ? $line->error : implode(', ', $line->errors))).'<br>';
		return $retour;
	}

	// Always an array: the callers read $res['error']
	return $retour;
}


/**
 * URL of the "forget" action of a transaction on the transactions page
 *
 * @param  int    $bankId        Dolibarr bank account id
 * @param  string $transactionId Qonto transaction id
 * @return string                URL with the CSRF token, which the action requires
 */
function bankimportapiForgetUrl($bankId, $transactionId)
{
	return dol_buildpath('/bankimportapi/bankimportapiindex.php', 1).'?id_bank='.((int) $bankId).'&action=forgetpaiement&transaction_id='.urlencode($transactionId).'&token='.newToken();
}

//Add line imported in database
function addImportedLine($id_line,$id_bank,$element_type,$ref_element){
	
	global $db,$user;

	// Always an array: the callers read $res['error']
	$retour = array('error' => 0, 'message' => '');

	$object = new importedline($db);

	$object->ref = $id_line;
	$object->fk_bank = $id_bank;
	$object->import_type = $element_type;
	$object->ref_element = $ref_element;
	$res = $object->create($user);

	if ($res < 0)
	{
		$retour['error']++;
		$retour['message'] .= dol_escape_htmltag($object->errorsToString()).'<br>';
		return $retour;
	}

	return $retour;
}

/**
 * Whether a Qonto transaction is already imported on a bank account
 *
 * The import endpoints check it before any write: a double click, a second tab, a second user or a retry
 * must not create a second payment and a second bank line for the same transaction.
 *
 * @param  string $id_line Qonto transaction id
 * @param  int    $id_bank Dolibarr bank account id
 * @return int             1 if imported, 0 if not, -1 on error (logged here: the callers only show a generic message)
 */
function isImportedLine($id_line, $id_bank)
{
	global $db;

	$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."bankimportapi_importedline";
	$sql .= " WHERE fk_bank = ".((int) $id_bank);
	$sql .= " AND ref = '".$db->escape($id_line)."'";
	$resql = $db->query($sql);
	if (!$resql) {
		dol_syslog(__FUNCTION__.' SQL error: '.$db->lasterror(), LOG_ERR);
		return -1;
	}
	$num = $db->num_rows($resql);
	$db->free($resql);

	return ($num > 0 ? 1 : 0);
}

/**
 * Forgets the imports of the Qonto transactions whose bank line is being deleted
 *
 * Called by the module trigger on BANKACCOUNTLINE_DELETE, before the core deletes the line and its links. Deleting
 * a payment in Dolibarr deletes its bank line: the transaction must then be importable again, instead of staying
 * marked as imported with a link to a payment that no longer exists. The core refuses to delete a reconciled line.
 *
 * @param  AccountLine $line Bank line being deleted
 * @return int               Number of marks forgotten, -1 on SQL error (logged here)
 */
function bankimportapiForgetBankLine($line)
{
	global $db;

	// Link of the bank line => type of the marks that point to it, as recorded by the imports and the "link" dialog:
	// the payment, except for a VAT, whose marks point to the VAT itself
	$markTypes = array(
		'payment' => 'payment',
		'payment_supplier' => 'payment_supplier',
		'payment_sc' => 'chargesociales',
		'payment_salary' => 'payment_salary',
		'payment_loan' => 'payment_loan',
		'payment_expensereport' => 'payment_expensereport',
		'payment_donation' => 'payment_donation',
		'payment_various' => 'payment_various',
		'vat' => 'tva',
	);

	$resql = $db->query("SELECT url_id, type FROM ".MAIN_DB_PREFIX."bank_url WHERE fk_bank = ".((int) $line->id));
	if (!$resql) {
		dol_syslog(__FUNCTION__.' SQL error: '.$db->lasterror(), LOG_ERR);
		return -1;
	}
	$links = array();
	while ($obj = $db->fetch_object($resql)) {
		if (!empty($markTypes[$obj->type])) {
			$links[] = $obj;
		}
	}
	$db->free($resql);

	$where = array();
	foreach ($links as $link) {
		if ($link->type == 'vat') {
			// A VAT paid in several times keeps its marks while another bank line still pays it: they can't be told
			// apart, and forgetting them all would let the other payments be imported a second time
			$resql = $db->query("SELECT COUNT(*) AS nb FROM ".MAIN_DB_PREFIX."bank_url WHERE type = 'vat' AND url_id = ".((int) $link->url_id)." AND fk_bank <> ".((int) $line->id));
			$obj = $resql ? $db->fetch_object($resql) : null;
			if (!$obj) {
				dol_syslog(__FUNCTION__.' SQL error: '.$db->lasterror(), LOG_ERR);
				return -1;
			}
			if ($obj->nb > 0) {
				continue;
			}
		}
		$where[] = "(import_type = '".$db->escape($markTypes[$link->type])."' AND ref_element = '".((int) $link->url_id)."')";
	}
	if (empty($where)) {
		return 0;
	}

	$sql = "DELETE FROM ".MAIN_DB_PREFIX."bankimportapi_importedline";
	$sql .= " WHERE fk_bank = ".((int) $line->fk_account)." AND (".implode(" OR ", $where).")";
	$resql = $db->query($sql);
	if (!$resql) {
		dol_syslog(__FUNCTION__.' SQL error: '.$db->lasterror(), LOG_ERR);
		return -1;
	}

	return $db->affected_rows($resql);
}

/**
 * Forgets the imports that point to a customer payment being deleted
 *
 * Paiement::delete() removes the links of its bank line before deleting the line, so bankimportapiForgetBankLine()
 * can't lead to the payment: the module trigger calls this function on PAYMENT_CUSTOMER_DELETE instead.
 *
 * @param  int $paymentId Id of the customer payment being deleted
 * @return int            Number of marks forgotten, -1 on SQL error (logged here)
 */
function bankimportapiForgetCustomerPayment($paymentId)
{
	global $db;

	$resql = $db->query("DELETE FROM ".MAIN_DB_PREFIX."bankimportapi_importedline WHERE import_type = 'payment' AND ref_element = '".((int) $paymentId)."'");
	if (!$resql) {
		dol_syslog(__FUNCTION__.' SQL error: '.$db->lasterror(), LOG_ERR);
		return -1;
	}

	return $db->affected_rows($resql);
}

/**
 * Ends the database transaction of an import: commit if every step succeeded, roll back otherwise
 *
 * An import is all or nothing: a failed step must not leave an element, a payment or a bank line without the
 * others, nor without the mark that keeps the transaction from being imported again. As the mark is written in
 * the same transaction, the unique key on the marks makes the second of two simultaneous imports of a
 * transaction fail on its mark and roll back entirely.
 *
 * @param  array  $retour  Result of the endpoint: 'error' count and 'message'
 * @param  int    $level   Transaction level before the $db->begin() of the import
 * @param  string $id_line Qonto transaction id
 * @param  int    $id_bank Dolibarr bank account id
 * @return array           $retour, with an error when the import could not be committed
 */
function bankimportapiImportEnd($retour, $level, $id_line, $id_bank)
{
	global $db, $langs;

	// A step that left its own transaction open would make commit() close only that one, and the import would be
	// lost when the connection closes
	if (!$retour['error'] && $db->transaction_opened == $level + 1 && $db->commit()) {
		return $retour;
	}

	if (!$retour['error']) {
		dol_syslog(__FUNCTION__.' import not committed, transaction level '.$db->transaction_opened.': '.$db->lasterror(), LOG_ERR);
		$retour['error']++;
		$retour['message'] = 'SQL error, see Dolibarr logs<br>';
	}
	while ($db->transaction_opened > $level) {
		$db->rollback();
	}

	// The other of two simultaneous imports of this transaction was committed first: say so, rather than the
	// database error of this one
	if (isImportedLine($id_line, $id_bank) > 0) {
		$retour['message'] = $langs->trans("TransactionAlreadyImported").'<br>';
	}

	return $retour;
}

/**
 * Copies the Qonto attachments of an imported transaction to the element of the import
 *
 * Files can't be rolled back: they are copied once the import is committed, and a failed copy is reported
 * without undoing the import.
 *
 * @param  array                       $retour          Result of the endpoint: 'error' count and 'message'
 * @param  int                         $bankId          Dolibarr bank account id
 * @param  CommonObject|CommonObject[] $object          Element created or paid by the import, or all of them at once, so
 *                                                      that Qonto is only asked once
 * @param  array                       $transactionLine Qonto transaction sent by the page
 * @return array                                        $retour, with a warning when the copy failed
 */
function bankimportapiCopyAttachments($retour, $bankId, $object, $transactionLine)
{
	global $conf, $langs;

	if ($retour['error'] || empty($conf->global->BANKIMPORTAPI_ALLOW_FILES_TRANSFERT) || empty($transactionLine['attachment_ids'])) {
		return $retour;
	}

	$message = '';
	try {
		$listed = bankimportapiListedAttachments($bankId, $transactionLine);
		$message = $listed['message'];
		if (!empty($listed['ids'])) {
			$elements = array();
			foreach (is_array($object) ? $object : array($object) as $element) {
				$label = empty($element->ref) ? $element->id : $element->ref;
				// Fetched again because an endpoint may change the object for its answer, and the copy builds the
				// directory from its ref
				if ($element->fetch($element->id) > 0) {
					$elements[] = $element;
				} else {
					$message .= dol_escape_htmltag($langs->transnoentitiesnoconv("AttachmentsElementUnreadable", $label)).'<br>';
				}
			}
			$res = empty($elements) ? array() : transferFiles($bankId, $elements, $listed['ids']);
			if (!empty($res['error'])) {
				$message .= $res['message'];
			}
		}
	} catch (Throwable $e) {
		// The import is committed: without an answer, the page would show it as failed and the user would try again
		dol_syslog(__FUNCTION__.' '.get_class($e).': '.$e->getMessage(), LOG_ERR);
		$message .= $langs->trans("AttachmentsCopyInterrupted").'<br>';
	}
	if ($message !== '') {
		$retour['message'] .= '<br>'.$langs->trans("AttachmentsNotCopied").' '.$message;
	}

	return $retour;
}

/**
 * Attachments asked by the page that Qonto lists for the imported transaction
 *
 * The ids come from the browser and the API key reads every attachment of the organization, so they are only kept
 * when Qonto itself gives them for this transaction. Qonto can't be asked for a transaction by its transaction_id:
 * the account is listed around the settlement date sent by the page. A wrong date only makes the transaction missing.
 *
 * @param  int   $bankId          Dolibarr bank account id
 * @param  array $transactionLine Qonto transaction sent by the page
 * @return array                  'ids' to copy, and 'message' (HTML) about the ones left out, empty if none
 */
function bankimportapiListedAttachments($bankId, $transactionLine)
{
	global $db, $langs;

	dol_include_once('/bankimportapi/class/bankapi.class.php');

	$settledAt = empty($transactionLine['settled_at']) ? 0 : (int) $transactionLine['settled_at'];
	$bankobject = new bankApi($db);
	$bankobject->getBankDatas($bankId, $settledAt - 60, $settledAt + 60);
	// Not found is not the same as not listed: only the last one says something about the attachment
	$id = $transactionLine['transaction_id'];
	$message = '';
	if (!empty($bankobject->error)) {
		// The answer of the API is not made for the user, and may hold an address
		dol_syslog(__FUNCTION__.' '.$bankobject->errorMsg, LOG_ERR);
		$message = $langs->transnoentitiesnoconv("AttachmentsLookupFailed");
	} elseif (!isset($bankobject->transaction[$id])) {
		$message = $langs->transnoentitiesnoconv($bankobject->transactionsTruncated ? "AttachmentsLookupTruncated" : "AttachmentsTransactionNotFound");
	}
	if ($message !== '') {
		return array('ids' => array(), 'message' => dol_escape_htmltag($message).'<br>');
	}

	$known = (array) $bankobject->transaction[$id]['attachment_ids'];
	$result = array('ids' => array(), 'message' => '');
	foreach (array_unique((array) $transactionLine['attachment_ids'], SORT_REGULAR) as $attachmentId) {
		if (in_array($attachmentId, $known, true)) {
			$result['ids'][] = $attachmentId;
		} else {
			$name = is_string($attachmentId) ? $attachmentId : json_encode($attachmentId);
			$result['message'] .= dol_escape_htmltag($langs->transnoentitiesnoconv("AttachmentNotOfTransaction", $name)).'<br>';
		}
	}

	return $result;
}

/**
 * Active VAT rates of the dictionary for the country of the company
 *
 * @return float[] Rates in percent, loaded once per request
 */
function bankimportapiDictionaryVatRates()
{
	global $db, $mysoc;
	static $rates = null;

	if ($rates === null) {
		require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
		$form = new Form($db);
		$rates = array();
		if ($form->load_cache_vatrates("'".$db->escape($mysoc->country_code)."'") > 0) {
			foreach ($form->cache_vatrates as $vat) {
				// A "not perceived but recoverable" rate (NPR) is a regime of its own, which an import never sets
				if (empty($vat['nprtva']) && !in_array((float) $vat['txtva'], $rates)) {
					$rates[] = (float) $vat['txtva'];
				}
			}
		}
	}

	return $rates;
}

/**
 * VAT rate of a line created from a transaction, recognized among the rates of the dictionary
 *
 * The VAT of a transaction is rounded to the cent, so on a small amount the ratio of the VAT to the amount without
 * VAT is not the rate: 0.33 of VAT on 2.00 gives 19.8 % instead of 20 %. The rate kept is the one whose VAT on the
 * amount without VAT is the closest to the VAT received, within one cent, and the highest one on a tie. When no
 * rate is that close (foreign VAT, several rates on one receipt), the rate is computed from the amounts.
 *
 * @param  float        $amountExcl Amount without VAT, above zero
 * @param  float        $vatAmount  VAT amount
 * @param  float[]|null $rates      Candidate rates in percent, the rates of the dictionary when null
 * @return float                    VAT rate in percent
 */
function bankimportapiVatRate($amountExcl, $vatAmount, $rates = null)
{
	if ($rates === null) {
		$rates = bankimportapiDictionaryVatRates();
	}
	rsort($rates, SORT_NUMERIC);

	$best = null;
	$bestGap = PHP_INT_MAX;
	foreach ($rates as $rate) {
		// In whole cents, since a difference of one cent can read 0.0100000000000002 in floats
		$gap = (int) round(abs(round($amountExcl * $rate / 100, 2) - $vatAmount) * 100);
		if ($gap < $bestGap) {
			$best = (float) $rate;
			$bestGap = $gap;
		}
	}

	return ($bestGap <= 1) ? $best : round(($vatAmount / $amountExcl) * 100, 1);
}


/**
 * Media type of a Content-Type, without its parameters (charset, name...)
 *
 * @param  string $contentType Content-Type
 * @return string              Media type in lower case, empty if none
 */
function bankimportapiMediaType($contentType)
{
	return strtolower(trim(explode(';', $contentType)[0]));
}

/**
 * Name of a stored attachment, from its URL and its type
 *
 * The name is the one of the URL, cleaned as the core does. The files are limited to the formats of a receipt, since
 * Dolibarr serves the documents to the browser: PDF, PNG and JPEG are the ones Qonto documents for its attachments,
 * and GIF is as harmless.
 *
 * @param  string      $url   URL of the file
 * @param  string|null $type  Media type of the file, null before the download, when only the extension can be checked
 * @param  string      $start First bytes of the file, 1024 unless it is shorter: PDF readers look for the header there
 * @return string             File name, empty when the extension, the type or the content is refused, or when they don't match
 */
function bankimportapiAttachmentName($url, $type = null, $start = '')
{
	// Extension => media types, and how the content starts. The PDF readers accept other bytes before the header, which
	// some producers write: refusing them would leave out valid receipts
	$formats = array(
		'pdf' => array(array('application/pdf'), '/%PDF-/'),
		'png' => array(array('image/png'), '/^\x89PNG\r\n\x1A\n/'),
		'jpg' => array(array('image/jpeg', 'image/jpg'), '/^\xFF\xD8\xFF/'),
		'jpeg' => array(array('image/jpeg', 'image/jpg'), '/^\xFF\xD8\xFF/'),
		'gif' => array(array('image/gif'), '/^GIF8[79]a/'),
	);

	$info = pathinfo(dol_basename(strtok($url, '?')));
	$extension = isset($info['extension']) ? strtolower($info['extension']) : '';
	if ($extension !== '' && !isset($formats[$extension])) {
		return '';
	}
	if ($type !== null) {
		if ($extension === '') {
			// Without an extension, the file would have no type at all once in the documents
			$names = array('application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/jpg' => 'jpg', 'image/gif' => 'gif');
			$extension = isset($names[$type]) ? $names[$type] : '';
		}
		// The type is only what the server says: the content must agree
		if ($extension === '' || !in_array($type, $formats[$extension][0], true) || !preg_match($formats[$extension][1], $start)) {
			return '';
		}
	}

	// We apply dol_string_nohtmltag also to clean file names (this remove duplicate spaces) because
	// this function is also applied when we make try to download file (by the GETPOST(filename, 'alphanohtml') call).
	return dol_string_nohtmltag(dol_sanitizeFileName($info['filename'].($extension !== '' ? '.'.$extension : '')));
}

/**
 * Directory of the documents of an element
 *
 * @param  CommonObject $object Element created or paid by the import
 * @return string               Full path, empty when the attachments can't go to this kind of element
 */
function bankimportapiAttachmentDir($object)
{
	global $conf;

	switch ($object->element) {
		case 'invoice_supplier':
			$object->fetch_thirdparty();
			return $conf->fournisseur->facture->dir_output.'/'.get_exdir($object->id, 2, 0, 0, $object, 'invoice_supplier').dol_sanitizeFileName($object->ref);
		case 'facture':
			return $conf->facture->dir_output.'/'.dol_sanitizeFileName($object->ref);
		case 'salary':
			return $conf->salaries->dir_output.'/'.dol_sanitizeFileName($object->id);
		case 'tva':
			return $conf->tax->dir_output.'/vat/'.dol_sanitizeFileName($object->ref);
		case 'chargesociales':
			return $conf->tax->dir_output.'/'.dol_sanitizeFileName($object->ref);
		default:
			return '';
	}
}

/**
 * Store a downloaded file in the documents of an element
 *
 * An existing document is never replaced: the same file is kept as it is, and another file of the same name is
 * stored beside it, with a number (name-2.pdf). The complete file gets its name in one step, by a hard link: unlike
 * rename(), link() fails when the name is taken. Where the disk or PHP does not allow it, nothing is stored.
 *
 * @param  resource $stream File
 * @param  int      $size   Size of the file, in bytes
 * @param  string   $dir    Directory, which exists
 * @param  string   $name   File name, already cleaned
 * @return string           Full path of the document, empty on failure, which leaves nothing behind
 */
function bankimportapiStoreAttachment($stream, $size, $dir, $name)
{
	// The warnings of the file functions would come before the JSON answer: they are silenced, and logged at the end
	error_clear_last();
	$temporary = $dir.'/.bankimportapi-'.bin2hex(random_bytes(8)).'.part';
	$handle = @fopen($temporary, 'xb');
	$stored = '';
	if ($handle) {
		try {
			$written = @rewind($stream) ? @stream_copy_to_stream($stream, $handle) : false;
			$closed = @fclose($handle);
			$handle = null;
			clearstatcache();
			if ($closed && $written === $size && @filesize($temporary) === $size && function_exists('link')) {
				$hash = @hash_file('sha256', $temporary);
				$info = pathinfo($name);
				$number = 1;
				do {
					$path = $dir.'/'.$info['filename'].($number > 1 ? '-'.$number : '').'.'.$info['extension'];
					$number++;
					$same = $hash !== false && is_file($path) && @filesize($path) === $size && @hash_file('sha256', $path) === $hash;
					if ($same || @link($temporary, $path)) {
						$stored = $path;
					}
					// Taken by another document, otherwise the link is not possible here
				} while ($stored === '' && file_exists($path));
			}
		} finally {
			if ($handle) {
				@fclose($handle);
			}
			if (!@unlink($temporary)) {
				dol_syslog(__FUNCTION__.' temporary file left: '.$temporary, LOG_WARNING);
			}
		}
	}
	if ($stored === '') {
		$error = error_get_last();
		dol_syslog(__FUNCTION__.' '.$name.' not stored in '.$dir.': '.($error ? $error['message'] : 'incomplete copy, or link() not available'), LOG_ERR);
	}

	return $stored;
}


/**
 * Transfert Qonto Files to Dolibarr
 *
 * Each file is downloaded once, whatever the number of elements. A file that is refused or can't be downloaded does
 * not stop the others.
 *
 * @param  int                         $bankId               Dolibarr bank account id
 * @param  CommonObject|CommonObject[] $object               Element, or elements, that receive the files
 * @param  string[]                    $listOfIdsAttachement Qonto attachment ids
 * @return array|string                                      Path of the last file, or 'error' count and 'message' (HTML)
 */
function transferFiles($bankId,$object,$listOfIdsAttachement){
	global $db,$conf, $langs;

	// 5 attachments, the most Qonto keeps on a transaction, of 15 MB, the size it documents for them
	$maxTotal = 5 * 15 * 1048576;
	// The same file goes to every invoice paid: twice the download, so that a receipt of 15 MB still goes to 10 of them
	$maxWritten = 2 * $maxTotal;

	// The failure branches below add to it: the callers read $res['error'] and $res['message']
	$retour = array('error' => 0, 'message' => '');
	$refuse = function ($message) use (&$retour) {
		$retour['error']++;
		$retour['message'] .= dol_escape_htmltag($message).'<br>';
	};

	dol_include_once('/bankimportapi/class/bankapi.class.php');
	dol_include_once('/core/lib/files.lib.php');

	$dirs = array();
	foreach (is_array($object) ? $object : array($object) as $element) {
		$dir = is_object($element) ? bankimportapiAttachmentDir($element) : '';
		if ($dir === '') {
			$refuse('Impossible to upload the file, The object is not an valide modulepart');
		} else {
			$dirs[] = $dir;
		}
	}
	if (empty($dirs)) {
		return $retour;
	}
	if (empty($listOfIdsAttachement)) {
		$refuse('Empty object or list of url');
	}

	$bankobject = new bankApi($db);
	$total = 0;
	$written = 0;
	$destfull = '';
	foreach (array_unique($listOfIdsAttachement) as $id) {
		$file = null;
		try {
			// The URL expires: it is asked just before the download, which can be long for the files before this one
			$url = $bankobject->getFile($bankId, $id);
			if (filter_var($url, FILTER_VALIDATE_URL) === false) {
				dol_syslog(__FUNCTION__.' '.$id.' no address: '.$bankobject->errorMsg, LOG_ERR);
				$refuse($langs->transnoentitiesnoconv("AttachmentAddressMissing", $id));
				continue;
			}
			$urlName = dol_basename(strtok($url, '?'));
			// Checked before the download too, which a refused extension does not need
			if (bankimportapiAttachmentName($url) === '') {
				$refuse($langs->transnoentitiesnoconv("AttachmentTypeRefused", $urlName));
				continue;
			}

			$maxSize = min(QontoApiClient::MAX_FILE_SIZE, $maxTotal - $total);
			if ($maxSize <= 0) {
				$refuse($langs->transnoentitiesnoconv("AttachmentsTotalTooLarge", $urlName, $maxTotal / 1048576));
				continue;
			}
			$received = 0;
			try {
				$file = QontoApiClient::downloadFile($url, $maxSize, $received);
			} catch (QontoApiException $e) {
				if ($e->getCode() != QontoApiClient::FILE_TOO_LARGE) {
					$refuse($langs->transnoentitiesnoconv("AttachmentDownloadFailed", $urlName, $e->getMessage()));
				} elseif ($maxSize < QontoApiClient::MAX_FILE_SIZE) {
					$refuse($langs->transnoentitiesnoconv("AttachmentsTotalTooLarge", $urlName, $maxTotal / 1048576));
				} else {
					$refuse($langs->transnoentitiesnoconv("AttachmentTooLarge", $urlName, $maxSize / 1048576));
				}
				continue;
			} finally {
				// A failed download has used the network too
				$total += $received;
			}

			// A storage server gives a generic type to a file stored without one: Qonto knows the real one
			$type = bankimportapiMediaType($file['type']);
			if (in_array($type, array('', 'application/octet-stream', 'binary/octet-stream'), true)) {
				$type = bankimportapiMediaType($bankobject->fileContentType);
			}
			$start = @fread($file['stream'], 1024);
			if ($start === false) {
				throw new RuntimeException('the temporary file can not be read');
			}
			$name = bankimportapiAttachmentName($url, $type, $start);
			if ($name === '') {
				$refuse($langs->transnoentitiesnoconv("AttachmentTypeRefused", $urlName));
			} else {
				$left = array();
				foreach ($dirs as $dir) {
					if ($written + $file['size'] > $maxWritten) {
						$left[] = basename($dir);
						continue;
					}
					dol_syslog('dolimportAPI_add_file_process upload_dir='.$dir, LOG_DEBUG);
					if (dol_mkdir($dir) < 0) {
						$refuse('Error using function dol_mkdir with parameter: '.$dir);
						continue;
					}
					$written += $file['size'];
					$path = bankimportapiStoreAttachment($file['stream'], $file['size'], $dir, $name);
					if ($path === '') {
						$refuse($name.' : '.$langs->transnoentitiesnoconv("ErrorFileNotUploaded"));
					} else {
						$destfull = $path;
					}
				}
				if (!empty($left)) {
					$refuse($langs->transnoentitiesnoconv("AttachmentsWrittenTooLarge", $name, implode(', ', $left), $maxWritten / 1048576));
				}
			}
		} catch (Throwable $e) {
			// One file must not cost the others, nor the messages already collected
			dol_syslog(__FUNCTION__.' '.$id.' '.get_class($e).': '.$e->getMessage(), LOG_ERR);
			$refuse($id.' : '.$langs->transnoentitiesnoconv("AttachmentsCopyInterrupted"));
		} finally {
			if ($file) {
				@fclose($file['stream']);
			}
		}
	}

	return $retour['error'] ? $retour : $destfull;
}


/**
 * Fill the per-invoice multicurrency arrays of a supplier payment, like core fourn/facture/paiement.php does.
 * PaiementFourn::create() reads them for each invoice in $paiement->amounts.
 *
 * @param PaiementFourn $paiement
 * @return void
 */
function setSupplierPaymentMulticurrency($paiement){
	global $db;

	$paiement->multicurrency_code = array();
	$paiement->multicurrency_tx = array();

	foreach($paiement->amounts as $key => $val){
		$tmpinvoice = new FactureFournisseur($db);
		$tmpinvoice->fetch($key);
		$paiement->multicurrency_code[$key] = $tmpinvoice->multicurrency_code;
		$paiement->multicurrency_tx[$key] = $tmpinvoice->multicurrency_tx;
	}
}

/**
 * Direction of a Qonto transaction, written as the "sens" of the various payments
 *
 * @param  array $transactionLine Transaction sent by the page
 * @return int                    1 for a credit (payment received), 0 for a debit (payment made)
 */
function bankimportapiTransactionSens($transactionLine)
{
	return (isset($transactionLine['side']) && $transactionLine['side'] === 'credit') ? 1 : 0;
}
