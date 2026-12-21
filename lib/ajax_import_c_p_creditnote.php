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
 * \file    bankimportapi/lib/ajax_import_c_p_creditnote.php
 * \ingroup bankimportapi
 * \brief   Create and pay a credit note from a transaction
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

dol_include_once('/fourn/class/fournisseur.facture.class.php');
dol_include_once('/fourn/class/paiementfourn.class.php');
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
$datefacturation = (!empty($formTab['datecreditnote']) && strlen($formTab['datecreditnote']) == 10)?convertDatePost($formTab['datecreditnote']):'';
$projectid = (empty($conf->projet->enabled))?null:(int) $formTab['projectid'];
$label = $formTab['label'];
$montant_ht = $formTab['montant_ht'];
$montant_tva = $formTab['montant_tva'];
$socid = (int) $formTab['socid_ajax_provider_invoices'];
$releve = $formTab['releve'];
$mode_reglement_id = (!empty($mode_reglement_id))?$mode_reglement_id:$formTab['mode_reglement_id'];
$sourceinvoice = (int) $formTab['fac_avoir'];

/*
$retour['error']++;
$retour['message'] .= '<br>idline: '.$id_line;
$retour['message'] .= '<br>date_op: '.$date_op;
$retour['message'] .= '<br>date_valeur: '.$date_valeur;
$retour['message'] .= '<br>label_banque: '.$label_banque;
$retour['message'] .= '<br>montant_ttc: '.$montant_ttc;
$retour['message'] .= '<br>mode_reglement_id: '.$mode_reglement_id;
$retour['message'] .= '<br><br>ref_element: '.$ref_element;
$retour['message'] .= '<br>datefacturation: '.$datefacturation;
$retour['message'] .= '<br>projectid: '.$projectid;
$retour['message'] .= '<br>label: '.$label;
$retour['message'] .= '<br>montant_ht: '.$montant_ht;
$retour['message'] .= '<br>montant_tva: '.$montant_tva;
$retour['message'] .= '<br>socid: '.$socid;
$retour['message'] .= '<br>releve: '.$releve;
$retour['message'] .= '<br>mode_reglement_id: '.$mode_reglement_id;
$retour['message'] .= '<br>sourceinvoice: '.$sourceinvoice;
*/


if($formTab['detail_type'] == "product"){
	$idprod = (int) $formTab['idprod'];
	$detail_achat = '';
	
}else{
	$detail_achat = $formTab['detail_achat'];
	$idprod =  0;
}

	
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

$montant_ttc = floatval($montant_ttc);
if (empty($montant_ttc) || !is_double($montant_ttc) || $montant_ttc < 0){
	$retour['error']++;
	$retour['message'] .= $langs->trans("AmountNotValid").'<br>';
}

if (!validateDate($datefacturation)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("DateBadFormat").'<br>';
}

if (!bankimportapiInvoicesAllowed('facture_fourn', array($sourceinvoice), $socid)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("SourceInvoiceShouldBeDefined").'<br>';
}

if (empty($ref_element)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("EmptyRefElement").'<br>';
}

if ($idprod > 0 ? !bankimportapiInEntity('product', 'product', $idprod) : empty($detail_achat)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("EmptyidLineDetails").'<br>';
}

if (!bankimportapiThirdpartyAllowed($socid)){
	$retour['error']++;
	$retour['message'] .= $langs->trans("ProviderNotValid").'<br>';
}

if ($montant_tva == "" || $montant_tva == 'auto'){
	$montant_ht = str_replace(',','.',$montant_ht);
	$montant_ht = floatval($montant_ht);
	$montant_ht = round($montant_ht,3);

	if (empty($montant_ht) || !is_double($montant_ht) || $montant_ht < 0){
		$retour['error']++;
		$retour['message'] .= $langs->trans("AmountNotValid").'<br>';
	}
	$montant_tva = $montant_ttc - $montant_ht;
}else{
	$montant_tva = str_replace(',','.',$montant_tva);
	$montant_tva = floatval($montant_tva);
	$montant_tva = round($montant_tva,3);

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
	//Créer facture fournisseur
	//----------------------------------------------------------------------------------------
	$object=new FactureFournisseur($db);
	$msg = array();
	
	if(getDolGlobalInt('BANKIMPORTAPI_GENERATE_UNIQUE_REF') == 1){
		$ref_supplier = $ref_element.' (#'.substr($now,6).')';
	}else{
		$ref_supplier = $ref_element;
	}
	
	$object->ref_supplier  = $ref_supplier;
	$object->libelle = $label;
	
	$object->socid         = $socid;
	// Timestamps: the core reads a 'Y-m-d H:i:s' string as GMT
	$object->date          = strtotime($datefacturation);
	$object->date_echeance = strtotime($datefacturation);

	$object->mode_reglement_id = $mode_reglement_id;
	$object->fk_project    = $projectid;
	$object->fk_account    = $bankId;

	// Proprietes particulieres a facture avoir
	$object->fk_facture_source = $sourceinvoice > 0 ? $sourceinvoice : '';
	$object->type = FactureFournisseur::TYPE_CREDIT_NOTE;

	$idFac = $object->create($user);
			
	if($idFac > 0){
		
		$desc = ($detail_achat)?$detail_achat:$ref_element;
		$pu = $montant_ttc;
		$tva_tx = bankimportapiVatRate($montant_ht, $montant_tva);
		$qty = 1;
		$type = 1;
		
		$result=$object->addline(
			$desc,
			$pu,
			$tva_tx,
			0, // localtax1_tx
			0, // localtax2_tx
			$qty,
			$idprod,
			0, // remise_percent
			0, // date_start
			0, // date_end
			0, // fk_code_ventilation
			0, // info_bits
			// $pu is the TTC of the transaction, so that the total is the amount paid: Dolibarr 20+ reads an empty base
			// type as HT and adds the VAT on top
			'TTC',
			$type,
			-1,
			0,
			array(), // array_options
			null, // fk_unit: the dialog has no unit, and the one of the product is not copied
			0, // origin_id
			0, // pu_devise: the amount is in the currency of the company
			''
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
	if(!$retour['error']){

		$tab = array();

		$newvalue = price2num($montant_ttc, 'MT');

		$tab[$idFac] = - abs($newvalue);
	
		$paiement = new PaiementFourn($db);
		$paiement->datepaye     = $date_op_tms;
		$paiement->amounts      = $tab;   // Array of amounts
		$paiement->multicurrency_amounts = $tab;
		$paiement->paiementid   = $mode_reglement_id;
		setSupplierPaymentMulticurrency($paiement);
		
		$paiement_id = $paiement->create($user, 1);
		if ($paiement_id < 0)
		{
			$retour['error']++;
			$retour['message'] .= dol_escape_htmltag($paiement->error).'<br>';
		}
		

		if(!$retour['error']){
			
			$paiement->fetch($paiement_id);
			$paiement->fetch_thirdparty();
			$bank_line_id=$paiement->addPaymentToBank($user, 'payment_supplier', '(SupplierInvoicePayment)', $bankId, '', '');
			if ($bank_line_id < 0)
			{
				$retour['error']++;
				$retour['message'] .= dol_escape_htmltag($paiement->error).'<br>';
			}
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