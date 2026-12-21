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
 * \file    bankimportapi/lib/ajax_import_c_p_fclient.php
 * \ingroup bankimportapi
 * \brief   Create and pay a customer invoice from a transaction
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

dol_include_once('/compta/facture/class/facture.class.php');
dol_include_once('/compta/paiement/class/paiement.class.php');
dol_include_once('/fourn/class/paiementfourn.class.php');
dol_include_once('/bankimportapi/lib/bankimportapi.lib.php');


$retour = array();
$retour['error'] = 0;
$retour['message'] = '';
$now = dol_now();

$langs->loadLangs(array("bankimportapi@bankimportapi", "other", "bills"));

//-----------------------------------------------------------------
//GET DATAS FROM POST
//-----------------------------------------------------------------

$formTab = json_decode($_POST['formTab'], true);
$transactionLine = json_decode($_POST['transactionLine'], true);
$bankId = GETPOST('bank_id', 'int');
$bank_rappro = GETPOST('bank_rappro', 'int');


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
$datefacturation = (!empty($formTab['datefacturationfclient']) && strlen($formTab['datefacturationfclient']) == 10)?convertDatePost($formTab['datefacturationfclient']):'';
$projectid = (empty($conf->projet->enabled))?null:$formTab['projectid'];
$label = $formTab['label'];
$montant_ht = $formTab['montant_ht'];
$montant_tva = $formTab['montant_tva'];
$socid = $formTab['socid_fclient'];
$releve = $formTab['releve'];
$mode_reglement_id = (!empty($mode_reglement_id))?$mode_reglement_id:$formTab['mode_reglement_id'];
$cond_reglement_id = $formTab['cond_reglement_id'];

if($formTab['detail_type'] == "product"){
	$idprod = $formTab['idprod'];
	$detail_achat = '';
	
}else{
	$detail_achat = $formTab['detail_achat'];
	$idprod =  0;
}

	
//-----------------------------------------------------------------
//CHECK DATAS
//-----------------------------------------------------------------
if (empty($bankId)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("EmptyBankid").'<br>';
}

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

$montant_ttc = floatval($montant_ttc);
if (empty($montant_ttc) || !is_double($montant_ttc) || $montant_ttc < 0){
	$retour['error']++;
	$retour['message'] .= $langs->trans("AmountNotValid").'<br>';
}

if (!validateDate($datefacturation)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("DateBadFormat").'<br>';
}

if (empty($ref_element)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("EmptyRefElement").'<br>';
}

if(empty($idprod) && empty($detail_achat)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("EmptyidLineDetails").'<br>';
}

if ($socid < 1){
	$retour['error']++;
	$retour['message'] .= $langs->trans("CustomerNotValid").'<br>';
}

if ($montant_tva == "" || $montant_tva == 'auto'){
	$montant_ht = str_replace(',','.',$montant_ht);
	$montant_ht = floatval($montant_ht);
	if (empty($montant_ht) || !is_double($montant_ht) || $montant_ht < 0){
		$retour['error']++;
		$retour['message'] .= $langs->trans("AmountNotValid").'<br>';
	}
	$montant_tva = $montant_ttc - $montant_ht;
}else{
	$montant_tva = str_replace(',','.',$montant_tva);
	$montant_tva = floatval($montant_tva);
	if (!is_double($montant_tva) || $montant_tva < 0){
		$retour['error']++;
		$retour['message'] .= $langs->trans("AmountNotValid").'<br>';
	}
	$montant_ht = $montant_ttc - $montant_tva;
}

if($montant_ht > $montant_ttc){
	$retour['error']++;
	$retour['message'] .= $langs->trans("HTNotHigherThanTTC").'<br>';
}

// Equal is refused too: no amount without VAT would be left to find the rate on
if($montant_tva >= $montant_ttc){
	$retour['error']++;
	$retour['message'] .= $langs->trans("TVANotHigherThanTTC").'<br>';
}


//echo json_encode($retour);
//exit();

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
	//Créer facture client
	//----------------------------------------------------------------------------------------
	$object = new Facture($db);
	$msg = array();
	
	if($conf->global->BANKIMPORTAPI_GENERATE_UNIQUE_REF == 1){
		$ref_customer = $ref_element.' (#'.substr($now,6).')';
	}else{
		$ref_customer = $ref_element;
	}
	
	
	$object->socid = $socid;
	$object->type            = Facture::TYPE_STANDARD;
	$object->ref             = $ref_customer;
	// Timestamp: the core adds the payment term days to it to compute the due date (a string gave a due date in 1970)
	// and reads a 'Y-m-d H:i:s' string as GMT
	$object->date            = strtotime($datefacturation);
	$object->ref_client      = $ref_customer;
	$object->fk_project = $projectid;
	$object->mode_reglement_id	= $mode_reglement_id;
	$object->fk_account = $bankId;
	$object->cond_reglement_id = $cond_reglement_id;



	$idFac = $object->create($user);
			
	if($idFac > 0){
		
		$desc = ($detail_achat)?$detail_achat:$ref_element;
		$tva_tx = bankimportapiVatRate($montant_ht, $montant_tva);
		$qty = 1;
		$type = 1;
		
		
		
	
		$arraylist = array('amount' => 'FixAmount', 'variable' => 'VarAmount');
		$descline = '(DEPOSIT)';

		if ($typeamount == 'amount') {
			$descline .= ' ('.price($valuedeposit, '', $langs, 0, - 1, - 1, (!empty($object->multicurrency_code) ? $object->multicurrency_code : $conf->currency)).')';
		} elseif ($typeamount == 'variable') {
			$descline .= ' ('.$valuedeposit.'%)';
		}

		$descline .= ' - '.$srcobject->ref;
		$result = $object->addline(
				$desc,
				0, // subprice: derived by the core from the price with VAT
				1, // quantity
				$tva_tx, // vat rate
				0, // localtax1_tx
				0, // localtax2_tx
				$idprod, // fk_product
				0, // remise_percent
				0, // date_start
				0, // date_end
				0,
				'', // info_bits
				0,
				// From the amount of the transaction with VAT, so that the total is the amount paid: a unit price
				// without VAT rounded to the cent gave a total one cent off, and the invoice stayed partly paid
				'TTC',
				$montant_ttc, // pu_ttc
				0, // product_type
				1,
				'',
				'',
				0,
				0,
				0,
				0
				//,$langs->trans('Deposit') //Deprecated
			);
	
	
		//----------------------------------------------------------------------------------------
		//Validation de la facture
		//----------------------------------------------------------------------------------------
		if($result > 0){
			
			$object->fetch($idFac);
			$object->fetch_thirdparty();
			
			$res = $object->validate($user,'',0);
			
			if($res <0){
				$retour['error']++;
				$retour['message'] .= dol_escape_htmltag($object->error).'<br>';
			}
		}else{
			$retour['error']++;
			$retour['message'] .= dol_escape_htmltag($object->error).'<br>';
		}
	}else{
		$retour['error']++;
		$retour['message'] .= dol_escape_htmltag($object->error).'<br>';
	}
	
	
		


	//----------------------------------------------------------------------------------------
	//Réglement de la facture
	//----------------------------------------------------------------------------------------
	if (!$retour['error'])
	{
		$tab[$idFac] = $montant_ttc;
		
		$paiement = new Paiement($db);
		$paiement->datepaye     = $date_op_tms;
		$paiement->amounts      = $tab;   // Array of amounts
		$paiement->multicurrency_amounts = $tab;
		$paiement->paiementid   = $mode_reglement_id;
		
		
		$paiement_id = $paiement->create($user, 1);
		if ($paiement_id < 0)
		{
			$retour['error']++;
			$retour['message'] .= dol_escape_htmltag($paiement->error).'<br>';
		}
	}

	if (!$retour['error'])
	{
		
		$paiement->fetch($paiement_id);
		$paiement->fetch_thirdparty();
		$bank_line_id=$paiement->addPaymentToBank($user, 'payment', '(CustomerInvoicePayment)', $bankId, '', '');
		
		if ($bank_line_id < 0)
		{
			$retour['error']++;
			$retour['message'] .= dol_escape_htmltag($paiement->error).'<br>';
		}
	}
	
	
	//Rapprocher le relevé
	if(!$retour['error'] && $bank_rappro){
		
		$res=rapprocher($releve,$bank_line_id);
		
		if ($res['error'])
		{
			$retour['error']++;
			$retour['message'] .= $res['message'].'<br>';
		}
	}

	
	//Ajouter import_done == 1
	if(!$retour['error']){
		$ref_element = $paiement_id;
		$element_type = $paiement->element;
		
		$res = addImportedLine($id_line,$bankId,$element_type,$ref_element);
		
		if ($res['error'])
		{
			$retour['error']++;
			$retour['message'] .= $res['message'].'<br>';
		}else{
			$retour['message'] .= $paiement->getNomUrl(1);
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