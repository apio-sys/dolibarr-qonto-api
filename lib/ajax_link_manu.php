<?php
/* Copyright (C) 2019 Florian Dufourg <florian.dufourg@gnl-solutions.com>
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
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */

/**
 * \file    bankimportapi/lib/ajax_link_manu.php
 * \ingroup bankimportapi
 * \brief   Link a transaction to an existing payment
 */

define('NOTOKENRENEWAL', 1); // Keep the token of the page valid for its next calls

$res=@include("../main.inc.php");					// For root directory
if (! $res && file_exists($_SERVER['DOCUMENT_ROOT']."/main.inc.php"))
	$res=@include($_SERVER['DOCUMENT_ROOT']."/main.inc.php"); // Use on dev env only
if (! $res) $res=@include("../../main.inc.php");		// For "custom" directory
if (! $res) $res=@include("../../../main.inc.php");		// For "custom" directory

// Access control (shared) - must run after main.inc.php has loaded $user.
$bankimportapiRequireWrite = true;
require_once __DIR__ . '/security_ajax.inc.php';

dol_include_once('/bankimportapi/lib/bankimportapi.lib.php');

$langs->loadLangs(array("bankimportapi@bankimportapi", "other"));

$retour = array();
$retour['error'] = 0;
$retour['message'] = '';
$now = dol_now();


//-----------------------------------------------------------------
//GET DATAS FROM POST
//-----------------------------------------------------------------

$formTab = json_decode($_POST['formTab'], true);
$transactionLine = json_decode($_POST['transactionLine'], true);

$bankId = (int) GETPOST('bank_id', 'int');


//echo json_encode($transactionLine);
//exit();

//-----------------------------------------------------------------
//PREPARE VARIABLES
//-----------------------------------------------------------------
$id_line = $transactionLine['transaction_id'];
$date_op = convertDatePost($transactionLine['emitted_at']);
if($date_op) $date_op_tms = strtotime($date_op);
$date_valeur = (empty($transactionLine['settled_at']))?$date_op:convertDatePost($transactionLine['settled_at']);
$label_banque = $transactionLine['label'];
$montant_ttc = $transactionLine['amount'];
$mode_reglement_id  = $transactionLine['mode_reglement_id'];

$link_type = $formTab['link_type'];
// Left empty for "no link", which has no payment
$payment_id = empty($formTab['payment_id']) ? '' : (int) $formTab['payment_id'];




	
//-----------------------------------------------------------------
//CHECK DATAS
//-----------------------------------------------------------------
$retour = bankimportapiCheckBankAccount($retour, $bankId);

/*
if (empty($mode_reglement_id)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("PaymentModeNotDefined").'<br>';
}
*/

if (empty($id_line)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("EmptyRowid").'<br>';
}

if (!validateDate($date_valeur)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("DateBadFormat").'<br>';
}

if (!validateDate($date_op)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("DateBadFormat").'<br>';
}

// Tested before the conversion: floatval() reads "12abc" as 12
if (!is_numeric($montant_ttc) || $montant_ttc <= 0){
	$retour['error']++;
	$retour['message'] .= $langs->trans("AmountNotValid").'<br>';
}
$montant_ttc = floatval($montant_ttc);



if (empty($link_type)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("LinkTypeNotDefined").'<br>';
}


if ($link_type != 'no_link' && !bankimportapiPaymentAllowed($link_type, $payment_id)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("PaymentNotDefined").'<br>';
}

// The list only offers the payments of the right direction, but it may have been filled for another transaction
if (!$retour['error'] && $link_type == 'payment_various'){
	$resql = $db->query("SELECT sens FROM ".MAIN_DB_PREFIX."payment_various WHERE rowid = ".((int) $payment_id));
	$payment = $resql ? $db->fetch_object($resql) : null;
	if (!$resql){
		dol_syslog('ajax_link_manu.php SQL error: '.$db->lasterror(), LOG_ERR);
		$retour['error']++;
		$retour['message'] .= 'SQL error, see Dolibarr logs<br>';
	}elseif (!$payment){
		$retour['error']++;
		$retour['message'] .= $langs->trans("PaymentNotDefined").'<br>';
	}elseif ((int) $payment->sens !== bankimportapiTransactionSens($transactionLine)){
		$retour['error']++;
		$retour['message'] .= $langs->trans("PaymentOtherDirection").'<br>';
	}
}


// Before any write: a transaction already imported on this bank account is refused, so that a double click,
// a second tab, a second user or a retry does not create a second payment and a second bank line
if (!$retour['error']) {
	$imported = isImportedLine($id_line, $bankId);
	if ($imported != 0) {
		$retour['error']++;
		$retour['message'] .= ($imported > 0 ? $langs->trans("TransactionAlreadyImported") : 'SQL error, see Dolibarr logs').'<br>';
	}
}

//-----------------------------------------------------------------
//CREATION
//-----------------------------------------------------------------
if (!$retour['error'])
{
		
	//Ajouter import_done == 1
	if(!$retour['error']){
		
		
		$ref_element = $payment_id;
		$element_type = $link_type;
		
		$res = addImportedLine($id_line,$bankId,$element_type,$ref_element);
		
		if ($res['error'])
		{
			$retour['error']++;
			$retour['message'] .= $res['message'].'<br>';
		}else{
			
			$retour['message'] .= flo_getNomUrl($ref_element,$element_type);

			$retour['message'] .= '<a class="link_forget" href="'.bankimportapiForgetUrl($bankId, $id_line).'">';
			$retour['message'] .= '<i style="margin-left:10px;" title="'.$langs->trans("ForgetImport").'" class="fas fa-unlink"></i>';
			$retour['message'] .= '</a>';
		}
	}
}


echo json_encode($retour);