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
 * \file    bankimportapi/lib/ajax_import_c_p_charge.php
 * \ingroup bankimportapi
 * \brief   Create and pay a social or fiscal tax from a transaction
 */

define('NOTOKENRENEWAL', 1); // Keep the token of the page valid for its next calls

$res=@include("../main.inc.php");					// For root directory
if (! $res && file_exists($_SERVER['DOCUMENT_ROOT']."/main.inc.php"))
	$res=@include($_SERVER['DOCUMENT_ROOT']."/main.inc.php"); // Use on dev env only
if (! $res) $res=@include("../../main.inc.php");		// For "custom" directory
if (! $res) $res=@include("../../../main.inc.php");		// For "custom" directory

// Access control (shared) - must run after main.inc.php has loaded $user.
$bankimportapiRequireWrite = true;
$bankimportapiRequireCreate = true;
require_once __DIR__ . '/security_ajax.inc.php';

dol_include_once('/compta/sociales/class/chargesociales.class.php');
dol_include_once('/compta/sociales/class/paymentsocialcontribution.class.php');
dol_include_once('/bankimportapi/lib/bankimportapi.lib.php');

$retour = array();
$retour['error'] = 0;
$retour['message'] = '';
$now = dol_now();

$langs->loadLangs(array("bankimportapi@bankimportapi", "other"));

//-----------------------------------------------------------------
//GET DATAS FROM POST
//-----------------------------------------------------------------
$formTab = json_decode($_POST['formTab'], true);
$transactionLine = json_decode($_POST['transactionLine'], true);

$bankId = (int) GETPOST('bank_id', 'int');
$bank_rappro = GETPOST('bank_rappro', 'int');

//echo json_encode($formTab);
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

$ref_element = $formTab['ref_element'];
$projectid = (empty($conf->projet->enabled))?null:(int) $formTab['projectid'];
$typecode = $formTab['typecode'];
$period_end_charge = (!empty($formTab['period_end_charge']) && strlen($formTab['period_end_charge']) == 10)?convertDatePost($formTab['period_end_charge']):'';
$releve = $formTab['releve'];
$mode_reglement_id = (!empty($mode_reglement_id))?$mode_reglement_id:$formTab['mode_reglement_id'];

	
//-----------------------------------------------------------------
//CHECK DATAS
//-----------------------------------------------------------------
$retour = bankimportapiCheckBankAccount($retour, $bankId);

if(!empty($bank_rappro) && empty($releve)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("ReleveNotDefined").'<br>';
}

if (empty($mode_reglement_id)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("PaymentModeNotDefined").'<br>';
}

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



if (empty($ref_element)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("EmptyRefElement").'<br>';
}

if (empty($typecode) || $typecode < 1){
	$retour['error']++;
	$retour['message'] .= $langs->trans("TypeCodeUndefine").'<br>';
}


if (!validateDate($period_end_charge)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("DateBadFormat").'<br>';
}


if (!empty($projectid) && !bankimportapiInEntity('projet', 'project', $projectid)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("ProjectNotValid").'<br>';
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
	// One transaction for the whole import, ended by bankimportapiImportEnd(): all or nothing
	$transactionLevel = $db->transaction_opened;
	$db->begin();

	//----------------------------------------------------------------------------------------
	//Créer charges
	//----------------------------------------------------------------------------------------
	$object = new ChargeSociales($db);
	$msg = array();
	
	$object->type				= $typecode;
	$object->lib				= $ref_element;
	// Timestamps, as the invoice endpoints do: the core reads a 'Y-m-d H:i:s' string as GMT and adds the current
	// time to the payment date, so an import made late in the evening was dated the next day.
	$object->date_ech			= $date_op_tms;
	$object->periode			= strtotime($period_end_charge);
	// Dolibarr 23 reads period in ChargeSociales::create(), older versions read periode
	$object->period				= $object->periode;
	$object->amount				= $montant_ttc;
	$object->mode_reglement_id	= $mode_reglement_id;
	$object->fk_account			= $bankId;
	$object->fk_project			= $projectid;
	
	$idCharge=$object->create($user);
	if ($idCharge <= 0)
	{
		$retour['error']++;
		$retour['message'] .= dol_escape_htmltag($object->error).'<br>';
	}
	
	
	//Créer réglement de la charge
	if (!$retour['error'])
	{

		// Create a line of payments
		$paiement = new PaymentSocialContribution($db);
		$paiement->chid         = $idCharge;
		$paiement->datepaye     = $date_op_tms;
		
		$tab = array();
		$tab[$idCharge] = $montant_ttc;
		$paiement->amounts      = $tab;   // Tableau de montant
		$paiement->paiementtype = $mode_reglement_id;

		$idCharges = $paiement->create($user, 1);
		
		if ($idCharges < 0)
		{
			$retour['error']++;
			$retour['message'] .= dol_escape_htmltag($paiement->error).'<br>';
		}

		if (!$retour['error'])
		{
			$res = $paiement->addPaymentToBank($user, 'payment_sc', '(SocialContributionPayment)', $bankId, '', '');
			
			if ($res < 0)
			{
				$retour['error']++;
				$retour['message'] .= dol_escape_htmltag($paiement->error).'<br>';
			}
		}
	}
	
	


	
	//Get ID bank
	if (!$retour['error'])
	{
		// $idCharges is the id of the payment created above: addPaymentToBank() links it to its bank line as 'payment_sc'
		$sql = "SELECT fk_bank FROM ".MAIN_DB_PREFIX."bank_url";
		$sql .= " WHERE url_id = ".((int) $idCharges);
		$sql .= " AND type = 'payment_sc'";
		
		$resql = $db->query($sql);
		$obj = $db->fetch_object($resql);
		
		$idPayment = $obj->fk_bank;
	}
	
	//Rapprocher le relevé
	if(!$retour['error'] && $bank_rappro && $idPayment){
		
		$res=rapprocher($releve,$idPayment);
		
		if ($res['error'])
		{
			$retour['error']++;
			$retour['message'] .= $res['message'].'<br>';
		}
	}

	
	//Ajouter import_done == 1
	if(!$retour['error']){
		$ref_element = $idCharges;
		$element_type = $object->element;
		
		$res = addImportedLine($id_line,$bankId,$element_type,$ref_element);
		
		if ($res['error'])
		{
			$retour['error']++;
			$retour['message'] .= $res['message'].'<br>';
		}else{
			$object->ref = $ref_element;
			$retour['message'] .= $object->getNomUrl(1);
			//$retour['message'] .= '<a class="link_forget" href="'.$_SERVER["PHP_SELF"].'?id_bank='.$bankId.'&action=forgetpaiement&transaction_id='.$id_line.'">';
			$retour['message'] .= '<a class="link_forget" href="'.bankimportapiForgetUrl($bankId, $id_line).'">';
			$retour['message'] .= '<i style="margin-left:10px;" title="'.$langs->trans("ForgetImport").'" class="fas fa-unlink"></i>';
			$retour['message'] .= '</a>';
		}
	}

	$retour = bankimportapiImportEnd($retour, $transactionLevel, $id_line, $bankId);
	$retour = bankimportapiCopyAttachments($retour, $bankId, $object, $transactionLine);
}


echo json_encode($retour);