<?php
/* Copyright (C) 2017  Laurent Destailleur <eldy@users.sourceforge.net>
 * Copyright (C) ---Put here your own copyright and developer email---
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file        class/bankapi.class.php
 * \ingroup     bankapi
 * \brief       This file is a CRUD class file for bankApi
 */

// Put here all includes required by your class file

dol_include_once('/compta/bank/class/account.class.php');

dol_include_once('/bankimportapi/class/qontoclient.class.php');

dol_include_once('/bankimportapi/class/bankcredentials.class.php');

dol_include_once('/core/class/commonobject.class.php');


/**
 * Class for bankapi
 */
class bankApi extends CommonObject
{
	// Pages of 100 transactions read at most for one display, so that a very wide period can't hang the page
	// (Qonto also refuses page x per_page above 10,000)
	const QONTO_MAX_PAGES = 50;

	public $dolibarrBankId;
	public $bankLabel;
	public $bankName;
	// Qonto credentials: private so that serializing this object (json_encode) can never expose them
	private $idBankApi;
	private $keyBankApi;
	public $dateFrom;
	public $dateFromTmstp;
	
	public $iban;
	public $bic;
	public $balance;
	public $authorized_balance;
	public $rappro;
	// true when the period has more transactions than QONTO_MAX_PAGES pages: only the most recent ones are listed
	public $transactionsTruncated = false;
	// Content-Type that Qonto gives for the attachment of the last getFile(), empty if none
	public $fileContentType = '';
	
/*
	public $transaction=array(
		array(	'transaction_id'=>'',
				'emitted_at'=>'',
				'settled_at'=>'',
				'label'=>'',
				'reference'=>'',
				'amount'=>'',
				'currency'=>'',
				'local_amount'=>'',
				'local_currency'=>'',
				'vat_amount'=>'',
				'side'=>'',
				'operation_type'=>'',	
				'attachment_ids'=>'',
				),
	);	
*/
	
	public $error;
	public $errorMsg;
	
	/**
	 * Constructor
	 *
	 * @param DoliDb $db Database handler
	 */
	public function __construct(DoliDB $db)
	{
		global $conf, $langs;

		$this->db = $db;
	}

	/**
	 * get Bank datas (transaction, soldes, IBAN)
	 *
	 * @param  User $user      User that creates
	 * @param  bool $notrigger false=launch triggers after, true=disable triggers
	 * @return int             <0 if KO, Id of created object if OK
	 */
	public function getBankDatas($bankId,$dateFromTmstp,$dateToTmstp)
	{
		global $conf, $langs;
		
		$this->error = 0;
		$this->errorMsg = '';
		
		$bankObject = new Account($this->db);
		$result = $bankObject->fetch($bankId);
		
		if($result<0){
			$this->error = 1;
			$this->errorMsg = 'Impossible to load Dolibarr bank Object';
			
			return $this;
		}
		
		
		$this->bankName = $bankObject->array_options['options_bank_name_api'];
		$this->loadCredentials($bankObject);
		$this->rappro = $bankObject->rappro;
		$this->bankLabel = $bankObject->ref;
		$this->dolibarrBankId = $bankId;
		$this->iban = $this->normalizeIban($bankObject->iban);

		
		if(empty($this->idBankApi) && !empty($this->bankName)){
			$this->error = 1;
			$this->errorMsg = $langs->transnoentitiesnoconv('BankApiLoginNotSet');
			
			return $this;
		}
		
		if(empty($this->keyBankApi) && !empty($this->bankName)){
			$this->error = 1;
			$this->errorMsg = $langs->transnoentitiesnoconv('BankApiKeyNotSet');
			
			return $this;
		}
			
		$this->dateFromTmstp = $dateFromTmstp;
		$this->dateFrom = date( 'Y-m-d\TH:i:sO', $this->dateFromTmstp );
		
		$this->dateToTmstp = $dateToTmstp;
		$this->dateTo = date( 'Y-m-d\TH:i:sO', $this->dateToTmstp );
		
		
		switch ($this->bankName) {
			case 'QONTO':
				$datas = $this->getQontoDatas();

				//print '<pre>'; print_r($datas); print '</pre>';exit;
				return $this;
				break;
			default:
				$this->error = 1;
				$this->errorMsg = 'Bank account is not configured for API (set "BANK API" on the bank account)';
				return $this;
			
		}
	}
	
	
	/**
	 * Load the API credentials of a bank account, left empty if they can't be read
	 *
	 * @param  Account $bankObject Loaded bank account
	 * @return void
	 */
	private function loadCredentials($bankObject)
	{
		$credentials = new BankApiCredentials($this->db);
		$values = $credentials->fetchForAccount($bankObject);
		$this->idBankApi = $values ? $values['login'] : '';
		$this->keyBankApi = $values ? $values['key'] : '';
	}


	/**
	 * Write an IBAN in a single way, so that two of them can be compared: an IBAN pasted from a PDF or a web page can
	 * come in lowercase, or with non-breaking spaces between its groups
	 *
	 * @param  string|null $iban IBAN as typed or as sent by Qonto
	 * @return string            IBAN in uppercase without any space, empty if there is none
	 */
	private function normalizeIban($iban)
	{
		return strtoupper((string) preg_replace('/\s+/u', '', (string) $iban));
	}


	/**
	 * get datas from QONTO API
	 * @return object
	 */
	private function getQontoDatas()
	{
		global $langs;

		// Required even when the organisation has a single account: nothing else tells that the API key is the one of
		// another organisation, whose transactions would be imported into this bank account
		if(empty($this->iban)){
			$this->error = 1;
			$this->errorMsg = $langs->transnoentitiesnoconv('BankApiIbanNotSet');
			return $this;
		}

		$qonto = new QontoApiClient($this->idBankApi, $this->keyBankApi);

		try {
			$organization = $qonto->getOrganization();

			if(empty($organization->bank_accounts)){
				$this->error = 1;
				$this->errorMsg = $langs->transnoentitiesnoconv('BankApiNoQontoAccount');
				return $this;
			}

			$qontoAccountIndex = null;
			foreach ($organization->bank_accounts as $key => $account) {
				if($this->normalizeIban($account->iban) === $this->iban){
					$qontoAccountIndex = $key;
					break;
				}
			}

			if($qontoAccountIndex === null){
				$this->error = 1;
				$this->errorMsg = $langs->transnoentitiesnoconv('BankApiIbanNotFound', $this->iban);
				return $this;
			}

			// All pages, not only the first one: Qonto sends 100 transactions per page at most, so the oldest
			// transactions of a busy period were missing, and so were their amounts in the totals.
			// Newest first, as shown before, so that a truncated list keeps the most recent transactions.
			$transactions = $qonto->listAllTransactions(array(
				'slug' => $organization->bank_accounts[$qontoAccountIndex]->slug, //slug required
				'iban' => $organization->bank_accounts[$qontoAccountIndex]->iban, //iban required
				'settled_at_from' => $this->dateFrom,
				'settled_at_to' => $this->dateTo,
				'sort_by' => 'settled_at:desc',
			), self::QONTO_MAX_PAGES);
			$this->transactionsTruncated = $transactions->truncated;
			
			$this->organization = $organization;
			$this->iban = $organization->bank_accounts[$qontoAccountIndex]->iban;
			//$this->bic = $organization->bank_accounts[0]->iban;
			$this->balance = $organization->bank_accounts[$qontoAccountIndex]->balance;
			$this->authorized_balance = $organization->bank_accounts[$qontoAccountIndex]->authorized_balance;

			$this->totalDebit = 0;
			$this->totalCredit = 0;

			$i=0;

	
			$this->transaction = array();

			foreach($transactions->transactions as $key=>$val){
				// A transaction settled while the pages are read shifts the next pages by one: the transaction
				// at the end of a page comes again at the start of the next one, and must be counted once.
				if(!empty($val->transaction_id) && !isset($this->transaction[$val->transaction_id])){

				
					$i = $val->transaction_id;

					
					
					$this->transaction[$i]['transaction_id'] = $val->transaction_id;
					$this->transaction[$i]['emitted_at'] = strtotime($val->emitted_at);
					$this->transaction[$i]['settled_at'] = strtotime($val->settled_at);
					$this->transaction[$i]['label'] = $val->label;
					$this->transaction[$i]['reference'] = $val->reference;
					$this->transaction[$i]['amount'] = $val->amount;
					$this->transaction[$i]['currency'] = $val->currency;
					$this->transaction[$i]['local_amount'] = $val->local_amount;
					$this->transaction[$i]['local_currency'] = $val->local_currency;
					$this->transaction[$i]['vat_amount'] = $val->vat_amount;
					$this->transaction[$i]['side'] = $val->side;
					$this->transaction[$i]['operation_type'] = $val->operation_type;
					$this->transaction[$i]['card_last_digits'] = $val->card_last_digits;
					
					//print '<pre>'; print_r($this->transaction); print '</pre>';exit;
					
					switch ($val->operation_type) {
						case "card":
							$this->transaction[$i]['mode_reglement_id'] = 6;
							break;
						case "cheque":
							$this->transaction[$i]['mode_reglement_id'] = 7;
							break;
						case "income":
							$this->transaction[$i]['mode_reglement_id'] = 2;
							break;
						case "transfer":
							$this->transaction[$i]['mode_reglement_id'] = 2;
							break;
						case "direct_debit":
							$this->transaction[$i]['mode_reglement_id'] = 3;
							break;
						case "qonto_fee":
							$this->transaction[$i]['mode_reglement_id'] = 3;
							break;
						default:
							$this->transaction[$i]['mode_reglement_id'] = '';
					}

					$this->transaction[$i]['attachment_ids'] = $val->attachment_ids;


					if($val->side == "credit"){
						$this->totalCredit += $val->amount;
					}else{
						$this->totalDebit += $val->amount;
					}
				}
			}
			
			return $this;
			
		} catch (QontoApiException $e) {
			$this->error = 1;
			$this->errorMsg = $e->getMessage();
			return $this;
		}
	}
	
	
	/**
	 * Return the object's data for debug display, without the API secret key or the database handler
	 *
	 * @return array
	 */
	public function getDebugInfo()
	{
		$data = get_object_vars($this);
		unset($data['db']);
		if (!empty($data['keyBankApi'])) {
			$data['keyBankApi'] = '********';
		}
		return $data;
	}


	/**
	 * Get the temporary download URL of a Qonto attachment
	 *
	 * @param  int           $bankId         Dolibarr bank account id
	 * @param  string        $attachment_id  Qonto attachment id
	 * @return string|false                  URL of the file, false on error (see errorMsg)
	 */
	public function getFile($bankId,$attachment_id)
	{
		global $conf;
		
		$this->error = 0;
		$this->errorMsg = '';
		$this->fileContentType = '';
		
		$bankObject = new Account($this->db);
		$result = $bankObject->fetch($bankId);
		
		if($result<=0){
			$this->error = 1;
			$this->errorMsg = 'Impossible to load Dolibarr bank Object';
			
			return false;
		}
		
		$this->loadCredentials($bankObject);
		
		if(empty($attachment_id)){
			$this->error = 1;
			$this->errorMsg = 'attachment_id is empty';
		
			return false;
		}
		
		if(empty($this->idBankApi)){
			$this->error = 1;
			$this->errorMsg = 'idBankApi is empty';
			
			return false;
		}
		
		if(empty($this->keyBankApi)){
			$this->error = 1;
			$this->errorMsg = 'keyBankApi is empty';
			
			return false;
		}
		
		
		
		try{
			$qonto = new QontoApiClient($this->idBankApi, $this->keyBankApi);
			$file = $qonto->getAttachment($attachment_id);
			$this->fileContentType = isset($file->file_content_type) ? (string) $file->file_content_type : '';
			return $file->url;
			//return $file;
			
		} catch (QontoApiException $e) {
			$this->error = 1;
			$this->errorMsg = $e->getMessage();
			
			return false;
		}
		
		
		
		
	}

}
